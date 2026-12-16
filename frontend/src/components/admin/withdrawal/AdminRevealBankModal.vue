<script setup lang="ts">
import { ref, watch } from 'vue'
import { AdminWithdrawalService } from '@/services/adminWithdrawalService'
import type { AdminRevealedBankAccount } from '@/types/adminWithdrawal'
import { mapWithdrawalApiError } from '@/utils/withdrawal'

const props = defineProps<{
  isOpen: boolean
  withdrawalId: number | null
  withdrawalCode: string
  bankName: string
  maskedAccount: string
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'revealed', result: AdminRevealedBankAccount): void
}>()

const reason = ref('')
const isSubmitting = ref(false)
const errorMessage = ref<string | null>(null)

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      reason.value = ''
      errorMessage.value = null
      isSubmitting.value = false
    } else {
      reason.value = ''
      errorMessage.value = null
    }
  }
)

async function handleSubmit() {
  if (isSubmitting.value || !props.withdrawalId) return

  const trimmed = reason.value.trim()
  if (trimmed.length < 5) {
    errorMessage.value = 'Lý do xem số tài khoản đầy đủ phải có ít nhất 5 ký tự.'
    return
  }
  if (trimmed.length > 500) {
    errorMessage.value = 'Lý do xem số tài khoản không được vượt quá 500 ký tự.'
    return
  }

  isSubmitting.value = true
  errorMessage.value = null

  try {
    const result = await AdminWithdrawalService.revealBankAccount(props.withdrawalId, {
      reason: trimmed,
    })
    emit('revealed', result)
  } catch (err: unknown) {
    errorMessage.value = mapWithdrawalApiError(
      err,
      'Không thể giải mã số tài khoản ngân hàng.'
    )
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="reveal-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="reveal-modal-title"
      @click.self="!isSubmitting && emit('close')"
    >
      <div class="reveal-modal-card">
        <header class="reveal-header">
          <div>
            <h3 id="reveal-modal-title" class="reveal-title">
              <i class="fa-solid fa-lock" aria-hidden="true"></i> Xác thực xem số tài khoản ngân hàng
            </h3>
            <p class="reveal-subtitle">
              Yêu cầu <strong>#{{ withdrawalCode }}</strong> · {{ bankName }} ({{ maskedAccount }})
            </p>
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

        <div class="reveal-body">
          <div class="audit-warning">
            <strong>Lưu ý bảo mật & Kiểm toán:</strong>
            <span>
              Thao tác giải mã số tài khoản sẽ được ghi nhận vĩnh viễn vào sổ kiểm toán bảo mật
              (ID Quản trị viên, thời gian, địa chỉ IP và lý do truy cập). Dữ liệu chỉ hiển thị tạm
              thời trên màn hình và tự động ẩn sau 60 giây.
            </span>
          </div>

          <div v-if="errorMessage" class="reveal-error" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ errorMessage }}
          </div>

          <label class="field-label" for="reveal-reason-input">
            Lý do xem số tài khoản đầy đủ <span class="req">*</span>
          </label>
          <textarea
            id="reveal-reason-input"
            v-model="reason"
            rows="3"
            maxlength="500"
            class="field-textarea"
            placeholder="Ví dụ: Đối chiếu thông tin thụ hưởng để thực hiện lệnh chuyển khoản đợt chi trả..."
            :disabled="isSubmitting"
          ></textarea>
          <div class="char-hint">{{ reason.trim().length }}/500 ký tự (tối thiểu 5 ký tự)</div>
        </div>

        <footer class="reveal-footer">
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
            class="btn-reveal-confirm"
            :disabled="isSubmitting || reason.trim().length < 5"
            @click="handleSubmit"
          >
            {{ isSubmitting ? 'Đang xác thực...' : 'Xác nhận & Hiện số tài khoản' }}
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.reveal-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  background-color: rgba(5, 9, 18, 0.82);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-md);
}

.reveal-modal-card {
  width: 100%;
  max-width: 500px;
  background-color: var(--color-bg-surface);
  border: 1px solid rgba(245, 158, 11, 0.4);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow-lg);
  overflow: hidden;
  display: flex;
  flex-direction: column;
}

.reveal-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-md);
  padding: var(--spacing-md) var(--spacing-lg);
  border-bottom: 1px solid var(--color-border);
  background-color: var(--color-bg-elevated);
}

.reveal-title {
  margin: 0;
  font-size: var(--font-size-base);
  font-weight: var(--font-weight-bold);
  color: #fbbf24;
}

.reveal-subtitle {
  margin: 4px 0 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.close-btn {
  background: transparent;
  border: none;
  color: var(--color-text-muted);
  cursor: pointer;
  font-size: 15px;
  padding: 4px;
}

.reveal-body {
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.audit-warning {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background-color: var(--color-warning-soft);
  border: 1px solid rgba(245, 158, 11, 0.35);
  color: #fde68a;
  font-size: var(--font-size-xs);
  line-height: var(--line-height-relaxed);
}

.reveal-error {
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: #fca5a5;
  font-size: var(--font-size-xs);
}

.field-label {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-primary);
}

.req {
  color: var(--color-danger);
}

.field-textarea {
  width: 100%;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-card);
  color: var(--color-text-primary);
  padding: 10px 12px;
  font-size: var(--font-size-sm);
  font-family: var(--font-family-sans);
  resize: vertical;
}

.field-textarea:focus {
  outline: none;
  border-color: var(--color-warning);
  box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.2);
}

.char-hint {
  font-size: 11px;
  color: var(--color-text-muted);
  text-align: right;
}

.reveal-footer {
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

.btn-reveal-confirm {
  padding: 8px 16px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(245, 158, 11, 0.5);
  background-color: var(--color-warning);
  color: var(--color-text-inverse);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
}

.btn-reveal-confirm:disabled,
.btn-cancel:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
</style>
