<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { CreatorWithdrawalService } from '@/services/creatorWithdrawalService'
import {
  formatCoin,
  formatDateTime,
  formatVnd,
  getWithdrawalStatusMeta,
  mapWithdrawalApiError,
} from '@/utils/withdrawal'
import WithdrawalStatusBadge from './WithdrawalStatusBadge.vue'
import PrivateQrPreview from './PrivateQrPreview.vue'
import type { CreatorWithdrawalDetail } from '@/types/withdrawal'

const props = defineProps<{
  isOpen: boolean
  withdrawalId: number | null
  refreshKey?: number
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'cancelled', detail: CreatorWithdrawalDetail): void
  (e: 'status-refreshed', detail: CreatorWithdrawalDetail): void
}>()

const detail = ref<CreatorWithdrawalDetail | null>(null)
const isLoading = ref(false)
const loadError = ref<string | null>(null)

const isConfirmCancelOpen = ref(false)
const cancelReason = ref('')
const isCancelling = ref(false)
const cancelError = ref<string | null>(null)

const showCancelAction = computed(
  () => Boolean(detail.value && detail.value.status === 'pending' && detail.value.can_cancel)
)

async function fetchDetail(id: number) {
  isLoading.value = true
  loadError.value = null
  cancelError.value = null
  try {
    detail.value = await CreatorWithdrawalService.getWithdrawalDetail(id)
  } catch (err: unknown) {
    loadError.value = mapWithdrawalApiError(err, 'Không thể tải chi tiết yêu cầu rút tiền.')
  } finally {
    isLoading.value = false
  }
}

watch(
  () => [props.isOpen, props.withdrawalId, props.refreshKey ?? 0] as const,
  ([open, id], prev) => {
    const isJustRefresh = Boolean(prev && prev[0] && open && prev[1] === id)
    if (!isJustRefresh) {
      isConfirmCancelOpen.value = false
      cancelReason.value = ''
      cancelError.value = null
    }
    if (open && id) {
      fetchDetail(id)
    } else if (!open) {
      detail.value = null
      loadError.value = null
    }
  },
  { immediate: true }
)

async function handleConfirmCancel() {
  if (!detail.value || isCancelling.value) return
  isCancelling.value = true
  cancelError.value = null

  try {
    const updated = await CreatorWithdrawalService.cancelWithdrawal(
      detail.value.id,
      cancelReason.value.trim() || null
    )
    detail.value = updated
    isConfirmCancelOpen.value = false
    cancelReason.value = ''
    emit('cancelled', updated)
  } catch (err: unknown) {
    cancelError.value = mapWithdrawalApiError(
      err,
      'Không thể hủy yêu cầu rút tiền. Trạng thái có thể đã được Quản trị viên cập nhật.'
    )
    // Refresh from server immediately so Creator sees the authoritative updated status (e.g. processing)
    try {
      const refreshed = await CreatorWithdrawalService.getWithdrawalDetail(detail.value.id)
      detail.value = refreshed
      isConfirmCancelOpen.value = false
      emit('status-refreshed', refreshed)
    } catch {
      // Keep error displayed
    }
  } finally {
    isCancelling.value = false
  }
}

function actorRoleLabel(role: string): string {
  if (role === 'creator') return 'Tác giả'
  if (role === 'admin') return 'Quản trị viên'
  return 'Hệ thống'
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-label="Chi tiết yêu cầu rút tiền"
      @click.self="!isCancelling && emit('close')"
    >
      <div class="modal-card">
        <header class="modal-header">
          <div class="header-title-group">
            <h3 class="modal-title">Chi tiết yêu cầu rút tiền</h3>
            <code v-if="detail" class="code-pill">{{ detail.withdrawal_code }}</code>
          </div>
          <button
            type="button"
            class="btn-close"
            :disabled="isCancelling"
            aria-label="Đóng"
            @click="emit('close')"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </header>

        <div v-if="isLoading" class="state-box">Đang tải chi tiết yêu cầu...</div>

        <div v-else-if="loadError" class="state-box state-error" role="alert">
          <p><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ loadError }}</p>
          <button
            v-if="withdrawalId"
            type="button"
            class="btn-secondary"
            @click="fetchDetail(withdrawalId)"
          >
            Thử lại
          </button>
        </div>

        <div v-else-if="detail" class="modal-body">
          <!-- Status & Financial Summary -->
          <div class="top-status-bar">
            <WithdrawalStatusBadge :status="detail.status" />
            <span class="created-at">Tạo lúc {{ formatDateTime(detail.created_at) }}</span>
          </div>

          <div v-if="cancelError" class="alert-error" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ cancelError }}
          </div>

          <div
            v-if="(detail.status === 'rejected' || detail.status === 'failed') && detail.reason"
            class="alert-error"
            role="status"
          >
            <strong>
              {{ detail.status === 'rejected' ? 'Lý do từ chối:' : 'Lý do chuyển khoản thất bại:' }}
            </strong>
            <span> {{ detail.reason }}</span>
          </div>

          <div class="detail-grid">
            <div class="detail-card">
              <h4 class="card-heading">Thông tin giao dịch</h4>
              <div class="info-row">
                <span>Số tiền yêu cầu</span>
                <strong>{{ formatVnd(detail.amount_vnd) }}</strong>
              </div>
              <div class="info-row">
                <span>Số Coin quy đổi</span>
                <strong class="coin-gold">{{ formatCoin(detail.amount_coin) }} Coin</strong>
              </div>
              <div class="info-row">
                <span>Phí giao dịch</span>
                <span>{{ formatVnd(detail.fee_vnd) }}</span>
              </div>
              <div class="info-row info-highlight">
                <span>Số tiền thực nhận</span>
                <strong class="text-success">{{ formatVnd(detail.net_amount_vnd) }}</strong>
              </div>
              <div v-if="detail.bank_transaction_reference" class="info-row">
                <span>Mã tham chiếu NH</span>
                <code class="mono-tag">{{ detail.bank_transaction_reference }}</code>
              </div>
              <div v-if="detail.processed_at" class="info-row">
                <span>Bắt đầu xử lý</span>
                <span>{{ formatDateTime(detail.processed_at) }}</span>
              </div>
              <div v-if="detail.paid_at" class="info-row">
                <span>Thời gian thanh toán</span>
                <span>{{ formatDateTime(detail.paid_at) }}</span>
              </div>
              <div v-if="detail.rejected_at" class="info-row">
                <span>Thời gian từ chối</span>
                <span>{{ formatDateTime(detail.rejected_at) }}</span>
              </div>
              <div v-if="detail.failed_at" class="info-row">
                <span>Thời gian ghi nhận lỗi</span>
                <span>{{ formatDateTime(detail.failed_at) }}</span>
              </div>
              <div v-if="detail.cancelled_at" class="info-row">
                <span>Thời gian hủy</span>
                <span>{{ formatDateTime(detail.cancelled_at) }}</span>
              </div>
            </div>

            <!-- Immutable Bank Snapshot (STRICTLY MASKED ONLY) -->
            <div class="detail-card">
              <h4 class="card-heading">Tài khoản nhận tiền</h4>
              <div class="info-row">
                <span>Ngân hàng</span>
                <strong>{{ detail.bank_name }}</strong>
              </div>
              <div v-if="detail.bank_code" class="info-row">
                <span>Mã ngân hàng</span>
                <span>{{ detail.bank_code }}</span>
              </div>
              <div class="info-row">
                <span>Chủ tài khoản</span>
                <strong>{{ detail.account_holder_name }}</strong>
              </div>
              <div class="info-row">
                <span>Số tài khoản</span>
                <code class="mono-tag">{{ detail.account_number_masked }}</code>
              </div>
              <div v-if="detail.branch" class="info-row">
                <span>Chi nhánh</span>
                <span>{{ detail.branch }}</span>
              </div>

              <div v-if="detail.has_qr_image && detail.qr_image_url" class="qr-snapshot-wrap">
                <span class="qr-caption">Ảnh QR snapshot đã lưu:</span>
                <PrivateQrPreview
                  :qr-url="detail.qr_image_url"
                  :alt="`Mã QR yêu cầu ${detail.withdrawal_code}`"
                />
              </div>
            </div>
          </div>

          <!-- Status Transition Timeline -->
          <div class="detail-card">
            <h4 class="card-heading">Lịch sử trạng thái</h4>
            <ol v-if="detail.status_histories.length > 0" class="timeline-list">
              <li v-for="entry in detail.status_histories" :key="entry.id" class="timeline-item">
                <div class="timeline-dot"></div>
                <div class="timeline-content">
                  <div class="timeline-head">
                    <strong>{{ getWithdrawalStatusMeta(entry.new_status).label }}</strong>
                    <span class="timeline-time">{{ formatDateTime(entry.created_at) }}</span>
                  </div>
                  <div class="timeline-actor">Thực hiện bởi: {{ actorRoleLabel(entry.actor_role) }}</div>
                  <p v-if="entry.reason" class="timeline-reason">{{ entry.reason }}</p>
                </div>
              </li>
            </ol>
            <p v-else class="empty-timeline">Chưa có lịch sử chuyển trạng thái.</p>
          </div>

          <!-- Cancel Confirmation Box (strictly pending only) -->
          <div v-if="showCancelAction && isConfirmCancelOpen" class="cancel-confirm-box">
            <h4 class="cancel-title">Xác nhận hủy yêu cầu rút tiền</h4>
            <p class="cancel-desc">
              Sau khi hủy, yêu cầu {{ detail.withdrawal_code }} sẽ chuyển sang trạng thái Đã hủy và hệ thống sẽ tự động hoàn lại {{ formatCoin(detail.amount_coin) }} Coin vào ví của bạn.
            </p>
            <textarea
              v-model="cancelReason"
              rows="2"
              maxlength="500"
              class="cancel-input"
              placeholder="Lý do hủy (tùy chọn)"
            ></textarea>
            <div class="cancel-actions">
              <button
                type="button"
                class="btn-secondary"
                :disabled="isCancelling"
                @click="isConfirmCancelOpen = false"
              >
                Không hủy nữa
              </button>
              <button
                type="button"
                class="btn-danger"
                :disabled="isCancelling"
                @click="handleConfirmCancel"
              >
                {{ isCancelling ? 'Đang hủy yêu cầu...' : 'Xác nhận hủy yêu cầu' }}
              </button>
            </div>
          </div>

          <footer class="modal-footer">
            <button
              v-if="showCancelAction && !isConfirmCancelOpen"
              type="button"
              class="btn-danger-outline"
              @click="isConfirmCancelOpen = true"
            >
              Hủy yêu cầu rút tiền
            </button>
            <button
              type="button"
              class="btn-secondary"
              :disabled="isCancelling"
              @click="emit('close')"
            >
              Đóng
            </button>
          </footer>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1000;
  background-color: rgba(5, 9, 18, 0.8);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-md);
}

.modal-card {
  width: 100%;
  max-width: 760px;
  max-height: 92vh;
  overflow-y: auto;
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-xl);
  box-shadow: var(--shadow-lg);
}

.modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-md) var(--spacing-lg);
  border-bottom: 1px solid var(--color-border);
}

.header-title-group {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.modal-title {
  margin: 0;
  font-size: var(--font-size-lg);
  color: var(--color-text-primary);
}

.code-pill,
.mono-tag {
  font-family: var(--font-family-mono);
  font-size: var(--font-size-xs);
  padding: 2px 8px;
  border-radius: var(--radius-xs);
  background-color: var(--color-bg-elevated);
  color: var(--color-primary);
}

.btn-close {
  background: transparent;
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-sm);
  color: var(--color-text-secondary);
  width: 30px;
  height: 30px;
  cursor: pointer;
}

.state-box {
  padding: var(--spacing-xl);
  text-align: center;
  color: var(--color-text-secondary);
}

.state-error {
  color: var(--color-danger);
}

.modal-body {
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.top-status-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.created-at {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.alert-error {
  padding: 10px 14px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
  font-size: var(--font-size-sm);
}

.detail-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-md);
}

.detail-card {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.card-heading {
  margin: 0 0 4px;
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  color: var(--color-primary);
}

.info-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.info-row strong {
  color: var(--color-text-primary);
  text-align: right;
}

.info-highlight {
  padding-top: 6px;
  border-top: 1px solid var(--color-border);
}

.coin-gold {
  color: var(--color-warning) !important;
}

.text-success {
  color: var(--color-success) !important;
}

.qr-snapshot-wrap {
  margin-top: 8px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.qr-caption {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.timeline-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.timeline-item {
  display: flex;
  gap: 10px;
  align-items: flex-start;
}

.timeline-dot {
  width: 10px;
  height: 10px;
  margin-top: 5px;
  border-radius: 50%;
  background-color: var(--color-primary);
  flex-shrink: 0;
}

.timeline-content {
  flex: 1;
  min-width: 0;
}

.timeline-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: var(--font-size-sm);
  color: var(--color-text-primary);
  flex-wrap: wrap;
}

.timeline-time {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.timeline-actor {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.timeline-reason {
  margin: 4px 0 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-primary);
  background-color: var(--color-bg-elevated);
  padding: 6px 10px;
  border-radius: var(--radius-sm);
}

.empty-timeline {
  margin: 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.cancel-confirm-box {
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.4);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.cancel-title {
  margin: 0;
  font-size: var(--font-size-sm);
  color: var(--color-danger);
}

.cancel-desc {
  margin: 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-primary);
  line-height: 1.5;
}

.cancel-input {
  width: 100%;
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-surface);
  color: var(--color-text-primary);
  font-size: var(--font-size-xs);
}

.cancel-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: var(--spacing-sm);
  padding-top: var(--spacing-sm);
  border-top: 1px solid var(--color-border);
  flex-wrap: wrap;
}

.btn-secondary {
  padding: 9px 16px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: var(--font-size-sm);
  cursor: pointer;
}

.btn-danger-outline {
  padding: 9px 16px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(239, 68, 68, 0.45);
  background-color: var(--color-danger-soft);
  color: var(--color-danger);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.btn-danger {
  padding: 9px 16px;
  border-radius: var(--radius-md);
  border: none;
  background-color: var(--color-danger);
  color: #fff;
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.btn-danger:disabled,
.btn-secondary:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

@media (max-width: 720px) {
  .detail-grid {
    grid-template-columns: 1fr;
  }
}
</style>
