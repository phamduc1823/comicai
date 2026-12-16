<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import {
  AdminWithdrawalService,
  getAllowedAdminTransitions,
  type AdminWithdrawalTransitionAction,
} from '@/services/adminWithdrawalService'
import type { AdminWithdrawalDetail, AdminWithdrawalSummary } from '@/types/adminWithdrawal'
import {
  formatCoin,
  formatVnd,
  generateIdempotencyKey,
  mapWithdrawalApiError,
} from '@/utils/withdrawal'

const props = defineProps<{
  isOpen: boolean
  action: AdminWithdrawalTransitionAction | null
  withdrawal: AdminWithdrawalDetail | AdminWithdrawalSummary | null
  canManage?: boolean
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'completed', payload: { message: string; data: AdminWithdrawalDetail }): void
}>()

const reason = ref('')
const bankTransactionReference = ref('')
const note = ref('')
const bankErrorCode = ref('')
const bankChannel = ref('')
const failureBankReference = ref('')

const isSubmitting = ref(false)
const errorMessage = ref<string | null>(null)

// Idempotency tracking: preserve key across retries of identical action + payload
const lastAttemptSignature = ref<string | null>(null)
const activeIdempotencyKey = ref<string | null>(null)

watch(
  () => [props.isOpen, props.action, props.withdrawal?.id] as const,
  ([open]) => {
    if (open) {
      reason.value = ''
      bankTransactionReference.value = ''
      note.value = ''
      bankErrorCode.value = ''
      bankChannel.value = ''
      failureBankReference.value = ''
      errorMessage.value = null
      isSubmitting.value = false
      lastAttemptSignature.value = null
      activeIdempotencyKey.value = null
    }
  }
)

const isTransitionAllowed = computed(() => {
  if (!props.withdrawal || !props.action) return false
  const allowed = getAllowedAdminTransitions(
    props.withdrawal.status,
    props.canManage !== false
  )
  return allowed.includes(props.action)
})

const modalMeta = computed(() => {
  switch (props.action) {
    case 'start_processing':
      return {
        title: 'Tiếp nhận xử lý yêu cầu rút tiền',
        transitionBadge: 'pending → processing',
        confirmLabel: 'Xác nhận tiếp nhận xử lý',
        variant: 'primary',
      }
    case 'reject':
      return {
        title: 'Từ chối yêu cầu rút tiền',
        transitionBadge: 'pending → rejected',
        confirmLabel: 'Xác nhận từ chối & Hoàn Coin',
        variant: 'danger',
      }
    case 'confirm_paid':
      return {
        title: 'Xác nhận đã chuyển khoản thành công',
        transitionBadge: 'processing → paid',
        confirmLabel: 'Xác nhận đã thanh toán',
        variant: 'success',
      }
    case 'mark_failed':
      return {
        title: 'Đánh dấu chuyển khoản ngân hàng thất bại',
        transitionBadge: 'processing → failed',
        confirmLabel: 'Xác nhận thất bại & Hoàn Coin',
        variant: 'danger',
      }
    default:
      return {
        title: 'Xử lý yêu cầu rút tiền',
        transitionBadge: '',
        confirmLabel: 'Xác nhận',
        variant: 'primary',
      }
  }
})

function resolveIdempotencyKey(signature: string): string {
  if (lastAttemptSignature.value === signature && activeIdempotencyKey.value) {
    return activeIdempotencyKey.value
  }
  const fresh = generateIdempotencyKey('aw')
  lastAttemptSignature.value = signature
  activeIdempotencyKey.value = fresh
  return fresh
}

async function handleSubmit() {
  if (isSubmitting.value || !props.withdrawal || !props.action) return

  if (!isTransitionAllowed.value) {
    errorMessage.value = 'Trạng thái hiện tại của yêu cầu không cho phép thực hiện thao tác này.'
    return
  }

  const reqId = props.withdrawal.id
  errorMessage.value = null

  if (props.action === 'reject') {
    const cleanReason = reason.value.trim()
    if (cleanReason.length < 3) {
      errorMessage.value = 'Lý do từ chối phải có ít nhất 3 ký tự.'
      return
    }
    if (cleanReason.length > 1000) {
      errorMessage.value = 'Lý do từ chối không được vượt quá 1000 ký tự.'
      return
    }
  }

  if (props.action === 'mark_failed') {
    const cleanReason = reason.value.trim()
    if (cleanReason.length < 3) {
      errorMessage.value = 'Lý do chuyển khoản thất bại phải có ít nhất 3 ký tự.'
      return
    }
    if (cleanReason.length > 1000) {
      errorMessage.value = 'Lý do thất bại không được vượt quá 1000 ký tự.'
      return
    }
  }

  if (props.action === 'confirm_paid') {
    if (bankTransactionReference.value.trim().length > 120) {
      errorMessage.value = 'Mã giao dịch ngân hàng không được vượt quá 120 ký tự.'
      return
    }
    if (note.value.trim().length > 500) {
      errorMessage.value = 'Ghi chú đối soát không được vượt quá 500 ký tự.'
      return
    }
  }

  const signature = JSON.stringify({
    id: reqId,
    action: props.action,
    reason: reason.value.trim(),
    bankRef: bankTransactionReference.value.trim(),
    note: note.value.trim(),
    errCode: bankErrorCode.value.trim(),
    channel: bankChannel.value.trim(),
    failRef: failureBankReference.value.trim(),
  })
  const idempotencyKey = resolveIdempotencyKey(signature)

  isSubmitting.value = true
  try {
    let result: { message: string; data: AdminWithdrawalDetail }

    if (props.action === 'start_processing') {
      result = await AdminWithdrawalService.startProcessing(reqId, idempotencyKey)
    } else if (props.action === 'confirm_paid') {
      result = await AdminWithdrawalService.confirmPaid(
        reqId,
        {
          bank_transaction_reference: bankTransactionReference.value.trim() || null,
          note: note.value.trim() || null,
        },
        idempotencyKey
      )
    } else if (props.action === 'reject') {
      result = await AdminWithdrawalService.rejectWithdrawal(
        reqId,
        { reason: reason.value.trim() },
        idempotencyKey
      )
    } else {
      result = await AdminWithdrawalService.markFailed(
        reqId,
        {
          reason: reason.value.trim(),
          bank_error_code: bankErrorCode.value.trim() || null,
          metadata: {
            bank_channel: bankChannel.value.trim() || undefined,
            bank_reference: failureBankReference.value.trim() || undefined,
          },
        },
        idempotencyKey
      )
    }

    emit('completed', result)
  } catch (err: unknown) {
    errorMessage.value = mapWithdrawalApiError(
      err,
      'Không thể thực hiện thao tác xử lý yêu cầu rút tiền.'
    )
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen && withdrawal && action"
      class="action-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="admin-withdrawal-action-title"
      @click.self="!isSubmitting && emit('close')"
    >
      <div class="action-modal-card">
        <header class="action-header">
          <div class="header-titles">
            <h3 id="admin-withdrawal-action-title" class="modal-title">
              {{ modalMeta.title }}
            </h3>
            <span class="fsm-pill">{{ modalMeta.transitionBadge }}</span>
          </div>
          <button
            v-if="!isSubmitting"
            type="button"
            class="close-btn"
            aria-label="Đóng"
            @click="emit('close')"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </header>

        <div class="action-body">
          <!-- Summary Box -->
          <div class="summary-grid">
            <div class="sum-row">
              <span class="sum-label">Mã yêu cầu:</span>
              <strong class="mono-amber">#{{ withdrawal.withdrawal_code }}</strong>
            </div>
            <div class="sum-row">
              <span class="sum-label">Người sáng tác:</span>
              <strong>{{ withdrawal.creator?.name || `Người sáng tác #${withdrawal.creator_id}` }}</strong>
            </div>
            <div class="sum-row">
              <span class="sum-label">Số tiền thanh toán:</span>
              <strong class="text-light">{{ formatVnd(withdrawal.net_amount_vnd) }}</strong>
            </div>
            <div class="sum-row">
              <span class="sum-label">Coin giữ chỗ:</span>
              <strong class="text-gold"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ formatCoin(withdrawal.amount_coin) }} Coin</strong>
            </div>
            <div class="sum-row">
              <span class="sum-label">Thụ hưởng:</span>
              <span>
                {{ withdrawal.bank_name }} · {{ withdrawal.account_holder_name }}
                ({{ withdrawal.account_number_masked }})
              </span>
            </div>
          </div>

          <!-- Financial Safety Notices per Action -->
          <div v-if="action === 'start_processing'" class="notice-box info">
            Sau khi tiếp nhận sang trạng thái <strong>Đang xử lý</strong>, người sáng tác sẽ không thể tự
            hủy yêu cầu này. Số Coin giữ chỗ vẫn giữ nguyên cho đến khi quản trị viên tất toán hoặc hoàn trả.
          </div>

          <div v-else-if="action === 'confirm_paid'" class="notice-box success">
            <strong>Bảo vệ sổ cái tài chính:</strong> Số Coin ({{ formatCoin(withdrawal.amount_coin) }}
            Coin) đã được khấu trừ giữ chỗ ngay khi người sáng tác gửi yêu cầu. Xác nhận đã thanh toán sẽ
            chốt tất toán và <strong>không trừ Coin lần thứ hai</strong>.
          </div>

          <div v-else-if="action === 'reject' || action === 'mark_failed'" class="notice-box warning">
            Hệ thống sẽ hoàn trả nguyên tử đúng
            <strong>{{ formatCoin(withdrawal.amount_coin) }} Coin</strong> giữ chỗ về ví và hạn mức
            khả rút của người sáng tác (chỉ hoàn đúng 1 lần duy nhất).
          </div>

          <div v-if="errorMessage" class="error-banner" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ errorMessage }}
          </div>

          <!-- Confirm Paid Fields -->
          <template v-if="action === 'confirm_paid'">
            <div class="form-group">
              <label class="field-label" for="paid-bank-ref">
                Mã tham chiếu giao dịch ngân hàng (Khuyến nghị)
              </label>
              <input
                id="paid-bank-ref"
                v-model="bankTransactionReference"
                type="text"
                maxlength="120"
                class="field-input mono"
                placeholder="VD: FT26335889911 / VCB-NAPAS-..."
                :disabled="isSubmitting"
              />
            </div>

            <div class="form-group">
              <label class="field-label" for="paid-note">Ghi chú đối soát (Tùy chọn)</label>
              <textarea
                id="paid-note"
                v-model="note"
                rows="2"
                maxlength="500"
                class="field-textarea"
                placeholder="Ghi chú nội bộ hoặc thông tin đợt chi trả..."
                :disabled="isSubmitting"
              ></textarea>
            </div>
          </template>

          <!-- Reject Fields -->
          <template v-else-if="action === 'reject'">
            <div class="form-group">
              <label class="field-label" for="reject-reason">
                Lý do từ chối yêu cầu <span class="req">*</span>
              </label>
              <textarea
                id="reject-reason"
                v-model="reason"
                rows="3"
                maxlength="1000"
                class="field-textarea"
                placeholder="Nhập rõ lý do từ chối để thông báo cho người sáng tác (tối thiểu 3 ký tự)..."
                :disabled="isSubmitting"
              ></textarea>
            </div>
          </template>

          <!-- Mark Failed Fields -->
          <template v-else-if="action === 'mark_failed'">
            <div class="form-group">
              <label class="field-label" for="failed-reason">
                Lý do chuyển khoản thất bại <span class="req">*</span>
              </label>
              <textarea
                id="failed-reason"
                v-model="reason"
                rows="3"
                maxlength="1000"
                class="field-textarea"
                placeholder="VD: Ngân hàng thụ hưởng từ chối giao dịch do sai tên chủ tài khoản..."
                :disabled="isSubmitting"
              ></textarea>
            </div>

            <div class="inline-fields">
              <div class="form-group">
                <label class="field-label" for="failed-error-code">Mã lỗi ngân hàng (Tùy chọn)</label>
                <input
                  id="failed-error-code"
                  v-model="bankErrorCode"
                  type="text"
                  maxlength="50"
                  class="field-input mono"
                  placeholder="VD: ERR_INVALID_ACC"
                  :disabled="isSubmitting"
                />
              </div>

              <div class="form-group">
                <label class="field-label" for="failed-channel">Kênh thanh toán (Tùy chọn)</label>
                <input
                  id="failed-channel"
                  v-model="bankChannel"
                  type="text"
                  maxlength="64"
                  class="field-input"
                  placeholder="VD: NAPAS247"
                  :disabled="isSubmitting"
                />
              </div>
            </div>

            <div class="form-group">
              <label class="field-label" for="failed-bank-ref">
                Mã tra soát lỗi ngân hàng (Tùy chọn)
              </label>
              <input
                id="failed-bank-ref"
                v-model="failureBankReference"
                type="text"
                maxlength="120"
                class="field-input mono"
                placeholder="Mã tham chiếu giao dịch bị hoàn/lỗi..."
                :disabled="isSubmitting"
              />
            </div>
          </template>
        </div>

        <footer class="action-footer">
          <button
            type="button"
            class="btn-cancel"
            :disabled="isSubmitting"
            @click="emit('close')"
          >
            Hủy bỏ
          </button>
          <button
            type="button"
            class="btn-submit"
            :class="`variant-${modalMeta.variant}`"
            :disabled="isSubmitting || !isTransitionAllowed"
            @click="handleSubmit"
          >
            {{ isSubmitting ? 'Đang xử lý...' : modalMeta.confirmLabel }}
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.action-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1150;
  background-color: rgba(5, 9, 18, 0.8);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-md);
}

.action-modal-card {
  width: 100%;
  max-width: 560px;
  max-height: 92vh;
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow-lg);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.action-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-md);
  padding: var(--spacing-md) var(--spacing-lg);
  border-bottom: 1px solid var(--color-border);
  background-color: var(--color-bg-elevated);
}

.header-titles {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.modal-title {
  margin: 0;
  font-size: var(--font-size-base);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
}

.fsm-pill {
  align-self: flex-start;
  font-family: var(--font-family-mono);
  font-size: 11px;
  padding: 2px 8px;
  border-radius: var(--radius-full);
  background-color: rgba(245, 158, 11, 0.14);
  border: 1px solid rgba(245, 158, 11, 0.35);
  color: #fbbf24;
}

.close-btn {
  background: transparent;
  border: none;
  color: var(--color-text-muted);
  font-size: 15px;
  cursor: pointer;
  padding: 4px;
}

.action-body {
  padding: var(--spacing-lg);
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.summary-grid {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: 12px 14px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.sum-row {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: var(--spacing-sm);
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.sum-label {
  color: var(--color-text-muted);
  white-space: nowrap;
}

.mono-amber {
  font-family: var(--font-family-mono);
  color: #fbbf24;
}

.text-light {
  color: var(--color-text-primary);
}

.text-gold {
  color: var(--color-warning);
}

.notice-box {
  padding: 10px 12px;
  border-radius: var(--radius-md);
  font-size: var(--font-size-xs);
  line-height: var(--line-height-relaxed);
}

.notice-box.info {
  background-color: var(--color-primary-soft);
  border: 1px solid rgba(56, 189, 248, 0.3);
  color: #bae6fd;
}

.notice-box.success {
  background-color: var(--color-success-soft);
  border: 1px solid rgba(16, 185, 129, 0.35);
  color: #a7f3d0;
}

.notice-box.warning {
  background-color: var(--color-warning-soft);
  border: 1px solid rgba(245, 158, 11, 0.35);
  color: #fde68a;
}

.error-banner {
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.4);
  color: #fca5a5;
  font-size: var(--font-size-xs);
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.inline-fields {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-sm);
}

.field-label {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-primary);
}

.req {
  color: var(--color-danger);
}

.field-input,
.field-textarea {
  width: 100%;
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-md);
  color: var(--color-text-primary);
  font-size: var(--font-size-sm);
  padding: 9px 12px;
  font-family: var(--font-family-sans);
}

.field-input.mono {
  font-family: var(--font-family-mono);
}

.field-input:focus,
.field-textarea:focus {
  outline: none;
  border-color: var(--color-warning);
  box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.2);
}

.action-footer {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--spacing-sm);
  padding: var(--spacing-md) var(--spacing-lg);
  border-top: 1px solid var(--color-border);
  background-color: var(--color-bg);
}

.btn-cancel {
  padding: 8px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background: transparent;
  color: var(--color-text-secondary);
  font-size: var(--font-size-sm);
  cursor: pointer;
}

.btn-submit {
  padding: 8px 18px;
  border-radius: var(--radius-md);
  border: none;
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.btn-submit.variant-primary {
  background-color: var(--color-warning);
  color: var(--color-text-inverse);
}

.btn-submit.variant-success {
  background-color: var(--color-success);
  color: var(--color-text-inverse);
}

.btn-submit.variant-danger {
  background-color: var(--color-danger);
  color: #ffffff;
}

.btn-submit:disabled,
.btn-cancel:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

@media (max-width: 600px) {
  .inline-fields {
    grid-template-columns: 1fr;
  }
}
</style>
