<script setup lang="ts">
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { getCoinPaymentStatusLabel, type CoinPaymentOrder } from '@/types/payment'
import { CoinPaymentService } from '@/services/coinPaymentService'
import { getErrorMessage } from '@/services/httpClient'

const props = defineProps<{
  isOpen: boolean
  order: CoinPaymentOrder | null
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'updated', updatedOrder: CoinPaymentOrder): void
}>()

// Copy feedback state
const copiedField = ref<string | null>(null)
let copyTimeout: ReturnType<typeof setTimeout> | null = null

// Countdown timer
const nowTime = ref(Date.now())
let timerInterval: ReturnType<typeof setInterval> | null = null

// Action states
const isNotifyingTransferred = ref(false)
const isCancelling = ref(false)
const actionError = ref<string | null>(null)
const actionSuccess = ref<string | null>(null)

onMounted(() => {
  timerInterval = setInterval(() => {
    nowTime.value = Date.now()
  }, 1000)

  if (typeof window !== 'undefined') {
    window.addEventListener('app:notification-received', handleRealtimeNotification)
  }
})

onBeforeUnmount(() => {
  if (timerInterval) clearInterval(timerInterval)
  if (copyTimeout) clearTimeout(copyTimeout)
  if (typeof window !== 'undefined') {
    window.removeEventListener('app:notification-received', handleRealtimeNotification)
  }
})

function handleRealtimeNotification(event: Event) {
  const customEv = event as CustomEvent
  const notif = customEv.detail?.notification
  if (notif?.type === 'coin_payment_approved' && props.order) {
    const metaOrderId = notif?.meta?.order_id
    const metaOrderCode = notif?.meta?.order_code
    if (metaOrderId === props.order.id || metaOrderCode === props.order.order_code) {
      actionSuccess.value = 'Giao dịch nạp Coin đã được xác nhận thành công! Coin đã được cộng vào ví của bạn.'
      emit('updated', {
        ...props.order,
        status: 'paid',
        paid_at: notif?.meta?.confirmed_at || new Date().toISOString(),
      })
    }
  }
}

const remainingSeconds = computed(() => {
  if (!props.order?.expires_at) return 0
  const expiresAtMs = new Date(props.order.expires_at).getTime()
  const diff = Math.floor((expiresAtMs - nowTime.value) / 1000)
  return Math.max(0, diff)
})

const isExpired = computed(() => {
  if (props.order?.status === 'expired') return true
  return remainingSeconds.value <= 0 && props.order?.status === 'pending'
})

const formattedCountdown = computed(() => {
  const mins = Math.floor(remainingSeconds.value / 60)
  const secs = remainingSeconds.value % 60
  return `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`
})

async function copyToClipboard(text: string, field: string) {
  try {
    await navigator.clipboard.writeText(text)
    copiedField.value = field
    if (copyTimeout) clearTimeout(copyTimeout)
    copyTimeout = setTimeout(() => {
      copiedField.value = null
    }, 2000)
  } catch {
    // Fallback if clipboard API is unavailable
    const el = document.createElement('textarea')
    el.value = text
    document.body.appendChild(el)
    el.select()
    document.execCommand('copy')
    document.body.removeChild(el)
    copiedField.value = field
    if (copyTimeout) clearTimeout(copyTimeout)
    copyTimeout = setTimeout(() => {
      copiedField.value = null
    }, 2000)
  }
}

async function handleMarkTransferred() {
  if (!props.order) return
  isNotifyingTransferred.value = true
  actionError.value = null
  actionSuccess.value = null

  try {
    const res = await CoinPaymentService.markTransferred(props.order.id)
    actionSuccess.value = 'Thông báo đã được ghi nhận! Giao dịch đang được xử lý. Coin sẽ được cộng vào ví sau khi hệ thống xử lý hoàn tất (tối đa 24 giờ).'
    emit('updated', res.data)
  } catch (err) {
    actionError.value = getErrorMessage(err, 'Không thể cập nhật trạng thái đơn hàng.')
  } finally {
    isNotifyingTransferred.value = false
  }
}

async function handleCancelOrder() {
  if (!props.order) return
  if (!confirm('Bạn có chắc chắn muốn hủy đơn nạp Coin này không?')) return

  isCancelling.value = true
  actionError.value = null
  actionSuccess.value = null

  try {
    const res = await CoinPaymentService.cancelOrder(props.order.id)
    actionSuccess.value = 'Đã hủy đơn nạp Coin thành công.'
    emit('updated', res.data)
  } catch (err) {
    actionError.value = getErrorMessage(err, 'Không thể hủy đơn hàng.')
  } finally {
    isCancelling.value = false
  }
}

function formatVND(amount: number): string {
  return amount.toLocaleString('vi-VN') + ' VNĐ'
}

function formatStatus(status: string): { label: string; class: string } {
  return getCoinPaymentStatusLabel(status, false)
}
</script>

<template>
  <div
    v-if="isOpen && order"
    class="modal-backdrop"
    role="dialog"
    aria-modal="true"
    aria-labelledby="qr-modal-title"
    @click.self="emit('close')"
  >
    <div class="modal-card">
      <!-- Modal Header -->
      <div class="modal-header">
        <div class="header-info">
          <div class="title-row">
            <h3 id="qr-modal-title" class="modal-title">THANH TOÁN NẠP COIN</h3>
            <span class="status-badge" :class="formatStatus(order.status).class">
              {{ formatStatus(order.status).label }}
            </span>
          </div>
          <span class="order-code-sub">Mã đơn: <strong>#{{ order.order_code }}</strong></span>
        </div>

        <button
          type="button"
          class="modal-close-btn"
          aria-label="Đóng"
          @click="emit('close')"
        >
          <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
      </div>

      <!-- Action Notices -->
      <div v-if="actionSuccess" class="alert-box alert-success" role="status">
        <span class="alert-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
        <span>{{ actionSuccess }}</span>
      </div>

      <div v-if="actionError" class="alert-box alert-error" role="alert">
        <span class="alert-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span>{{ actionError }}</span>
      </div>

      <!-- Modal Body (Two columns on desktop) -->
      <div class="modal-body">
        <!-- Left Column: Dynamic QR Code & Timer -->
        <div class="qr-column">
          <div class="qr-frame" :class="{ 'is-expired': isExpired }">
            <img
              v-if="order.qr_url"
              :src="order.qr_url"
              :alt="`Mã QR thanh toán đơn #${order.order_code}`"
              class="qr-image"
            />
            <div v-else class="qr-placeholder">
              <span>Đang tải mã QR...</span>
            </div>

            <!-- Overlay if expired -->
            <div v-if="isExpired && order.status !== 'paid'" class="qr-expired-overlay">
              <span class="expired-icon"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span>
              <span class="expired-title">Mã QR đã hết hạn</span>
              <span class="expired-hint">Nếu bạn đã chuyển khoản, giao dịch vẫn sẽ được xử lý.</span>
            </div>
          </div>

          <!-- Countdown Bar -->
          <div v-if="order.status === 'pending' || order.status === 'awaiting_verification'" class="timer-card">
            <div class="timer-label-row">
              <span class="timer-label">Thời hạn thanh toán QR:</span>
              <span class="timer-val" :class="{ 'text-danger': remainingSeconds < 120 }">
                {{ isExpired ? '00:00 (Hết hạn)' : formattedCountdown }}
              </span>
            </div>
            <div class="timer-progress-bg">
              <div
                class="timer-progress-fill"
                :style="{ width: isExpired ? '0%' : `${Math.min(100, (remainingSeconds / 600) * 100)}%` }"
              ></div>
            </div>
          </div>
        </div>

        <!-- Right Column: Bank Details & Copyable Fields -->
        <div class="details-column">
          <!-- Overview Strip -->
          <div class="overview-box">
            <div class="overview-item">
              <span class="item-label">Gói Coin nạp</span>
              <strong class="item-val font-accent"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ order.coin_amount }} Coin</strong>
            </div>
            <div class="overview-item">
              <span class="item-label">Số tiền cần chuyển</span>
              <strong class="item-val font-price">{{ formatVND(order.payment_amount) }}</strong>
            </div>
          </div>

          <!-- Bank Details Fields -->
          <div class="fields-list">
            <!-- Bank Name -->
            <div class="field-item">
              <span class="field-title">Ngân hàng thụ hưởng:</span>
              <div class="field-val-wrap">
                <strong class="field-val-text">{{ order.bank_code || 'MBBank' }}</strong>
              </div>
            </div>

            <!-- Account Name -->
            <div class="field-item">
              <span class="field-title">Chủ tài khoản:</span>
              <div class="field-val-wrap">
                <strong class="field-val-text text-uppercase">{{ order.bank_account_name }}</strong>
              </div>
            </div>

            <!-- Account Number with Copy -->
            <div class="field-item highlight-field">
              <span class="field-title">Số tài khoản:</span>
              <div class="field-val-wrap">
                <span class="field-mono">{{ order.bank_account_number }}</span>
                <button
                  type="button"
                  class="btn-copy"
                  :class="{ 'copied': copiedField === 'account_number' }"
                  @click="copyToClipboard(order.bank_account_number, 'account_number')"
                >
                  <template v-if="copiedField === 'account_number'"><i class="fa-solid fa-check" aria-hidden="true"></i> Đã chép</template><template v-else>Sao chép</template>
                </button>
              </div>
            </div>

            <!-- Payment Amount with Copy -->
            <div class="field-item highlight-field">
              <span class="field-title">Số tiền chính xác:</span>
              <div class="field-val-wrap">
                <span class="field-mono font-bold text-success">{{ formatVND(order.payment_amount) }}</span>
                <button
                  type="button"
                  class="btn-copy"
                  :class="{ 'copied': copiedField === 'amount' }"
                  @click="copyToClipboard(String(order.payment_amount), 'amount')"
                >
                  <template v-if="copiedField === 'amount'"><i class="fa-solid fa-check" aria-hidden="true"></i> Đã chép</template><template v-else>Sao chép</template>
                </button>
              </div>
            </div>

            <!-- Transfer Content with Copy (Crucial!) -->
            <div class="field-item transfer-content-field">
              <div class="field-title-row">
                <span class="field-title font-bold text-warning">Nội dung chuyển khoản bắt buộc:</span>
                <span class="field-req-badge">Bắt buộc chính xác</span>
              </div>
              <div class="field-val-wrap content-wrap">
                <span class="field-mono content-mono">{{ order.transfer_content }}</span>
                <button
                  type="button"
                  class="btn-copy btn-copy-primary"
                  :class="{ 'copied': copiedField === 'transfer_content' }"
                  @click="copyToClipboard(order.transfer_content, 'transfer_content')"
                >
                  <template v-if="copiedField === 'transfer_content'"><i class="fa-solid fa-check" aria-hidden="true"></i> Đã sao chép</template><template v-else>Sao chép nội dung</template>
                </button>
              </div>
            </div>
          </div>

          <!-- Bottom Instruction Note -->
          <div class="notice-card">
            <span class="notice-icon" aria-hidden="true"><i class="fa-solid fa-circle-info" aria-hidden="true"></i></span>
            <p class="notice-text">
              Sau khi chuyển khoản thành công, giao dịch sẽ được xử lý. Coin sẽ được cộng vào ví trong thời gian tối đa <strong>24 giờ</strong>.
            </p>
          </div>
        </div>
      </div>

      <!-- Modal Footer Action Bar -->
      <div class="modal-footer">
        <button
          v-if="order.status === 'pending' || order.status === 'awaiting_verification'"
          type="button"
          class="btn-cancel-order"
          :disabled="isCancelling || isNotifyingTransferred"
          @click="handleCancelOrder"
        >
          {{ isCancelling ? 'Đang hủy...' : 'Hủy đơn này' }}
        </button>

        <div class="footer-right-actions">
          <button
            type="button"
            class="btn-close-secondary"
            @click="emit('close')"
          >
            Đóng
          </button>

          <button
            v-if="order.status === 'pending'"
            type="button"
            class="btn-transferred"
            :disabled="isNotifyingTransferred || isCancelling"
            @click="handleMarkTransferred"
          >
            <span v-if="isNotifyingTransferred" class="btn-spinner"></span>
            <span>{{ isNotifyingTransferred ? 'Đang gửi...' : 'Tôi đã chuyển khoản' }}</span>
          </button>

          <span
            v-else-if="order.status === 'awaiting_verification'"
            class="awaiting-label"
          >
            <i class="fa-solid fa-hourglass-half" aria-hidden="true"></i> Giao dịch đang được xử lý
          </span>

          <span
            v-else-if="order.status === 'paid'"
            class="paid-label"
          >
            <i class="fa-solid fa-check" aria-hidden="true"></i> Đã xác nhận & cộng {{ order.coin_amount }} Coin
          </span>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop {
  position: fixed;
  inset: 0;
  background-color: rgba(11, 15, 25, 0.88);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1050;
  padding: var(--spacing-md);
  animation: fadeIn 0.2s ease-out;
}

@keyframes fadeIn {
  from { opacity: 0; }
  to { opacity: 1; }
}

.modal-card {
  background: var(--color-bg-card, #151e32);
  border: 1px solid rgba(56, 189, 248, 0.25);
  border-radius: var(--radius-lg, 16px);
  width: 100%;
  max-width: 820px;
  max-height: 92vh;
  display: flex;
  flex-direction: column;
  box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6), 0 0 35px rgba(56, 189, 248, 0.12);
  overflow: hidden;
  animation: slideUp 0.25s cubic-bezier(0.16, 1, 0.3, 1);
}

@keyframes slideUp {
  from {
    transform: translateY(16px) scale(0.98);
    opacity: 0;
  }
  to {
    transform: translateY(0) scale(1);
    opacity: 1;
  }
}

.modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-md) var(--spacing-xl);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(15, 23, 42, 0.6);
}

.title-row {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
}

.modal-title {
  margin: 0;
  font-size: var(--font-size-md, 16px);
  font-weight: 700;
  color: #38bdf8;
  letter-spacing: 0.5px;
}

.status-badge {
  padding: 3px 10px;
  border-radius: 9999px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
}

.status-pending {
  background: rgba(245, 158, 11, 0.15);
  color: #fbbf24;
  border: 1px solid rgba(245, 158, 11, 0.3);
}

.status-awaiting,
.status-processing {
  background: rgba(14, 165, 233, 0.15);
  color: #38bdf8;
  border: 1px solid rgba(14, 165, 233, 0.3);
}

.status-paid {
  background: rgba(16, 185, 129, 0.15);
  color: #34d399;
  border: 1px solid rgba(16, 185, 129, 0.3);
}

.status-expired {
  background: rgba(100, 116, 139, 0.2);
  color: #94a3b8;
  border: 1px solid rgba(100, 116, 139, 0.3);
}

.status-cancelled {
  background: rgba(239, 68, 68, 0.15);
  color: #f87171;
  border: 1px solid rgba(239, 68, 68, 0.3);
}

.status-rejected {
  background: rgba(239, 68, 68, 0.2);
  color: #fca5a5;
  border: 1px solid rgba(239, 68, 68, 0.4);
}

.order-code-sub {
  font-size: var(--font-size-xs, 12px);
  color: var(--color-text-muted, #94a3b8);
}

.order-code-sub strong {
  color: #f1f5f9;
}

.modal-close-btn {
  background: transparent;
  border: none;
  color: var(--color-text-muted, #94a3b8);
  font-size: 18px;
  cursor: pointer;
  padding: 6px;
  border-radius: var(--radius-sm, 6px);
  transition: all 0.2s ease;
}

.modal-close-btn:hover {
  color: #ffffff;
  background: rgba(255, 255, 255, 0.1);
}

.alert-box {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  padding: 10px var(--spacing-xl);
  font-size: var(--font-size-sm, 13px);
  border-bottom: 1px solid transparent;
}

.alert-success {
  background: rgba(16, 185, 129, 0.12);
  color: #34d399;
  border-color: rgba(16, 185, 129, 0.25);
}

.alert-error {
  background: rgba(239, 68, 68, 0.12);
  color: #fca5a5;
  border-color: rgba(239, 68, 68, 0.25);
}

.modal-body {
  display: grid;
  grid-template-columns: 290px 1fr;
  gap: var(--spacing-xl);
  padding: var(--spacing-lg) var(--spacing-xl);
  overflow-y: auto;
  flex: 1;
}

@media (max-width: 768px) {
  .modal-body {
    grid-template-columns: 1fr;
    gap: var(--spacing-lg);
  }
}

.qr-column {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--spacing-md);
}

.qr-frame {
  position: relative;
  width: 250px;
  height: 250px;
  background: #ffffff;
  border-radius: var(--radius-md, 12px);
  padding: 10px;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.4);
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
}

.qr-frame.is-expired .qr-image {
  filter: blur(3px) grayscale(80%);
  opacity: 0.5;
}

.qr-image {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.qr-placeholder {
  color: #64748b;
  font-size: 13px;
  font-weight: 500;
}

.qr-expired-overlay {
  position: absolute;
  inset: 0;
  background: rgba(15, 23, 42, 0.85);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-md);
  text-align: center;
}

.expired-icon {
  font-size: 28px;
  margin-bottom: 4px;
}

.expired-title {
  color: #fca5a5;
  font-weight: 700;
  font-size: 13px;
}

.expired-hint {
  color: #cbd5e1;
  font-size: 11px;
  margin-top: 4px;
  line-height: 1.4;
}

.timer-card {
  width: 100%;
  background: rgba(15, 23, 42, 0.6);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: var(--radius-md, 10px);
  padding: 10px var(--spacing-md);
}

.timer-label-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: var(--font-size-xs, 12px);
  margin-bottom: 6px;
}

.timer-label {
  color: var(--color-text-muted, #94a3b8);
}

.timer-val {
  font-weight: 700;
  font-family: monospace;
  font-size: 14px;
  color: #38bdf8;
}

.timer-val.text-danger {
  color: #ef4444;
}

.timer-progress-bg {
  width: 100%;
  height: 4px;
  background: rgba(255, 255, 255, 0.1);
  border-radius: 9999px;
  overflow: hidden;
}

.timer-progress-fill {
  height: 100%;
  background: linear-gradient(90deg, #38bdf8, #0284c7);
  transition: width 1s linear;
}

.details-column {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.overview-box {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-md);
  background: rgba(15, 23, 42, 0.6);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: var(--radius-md, 10px);
  padding: 10px var(--spacing-md);
}

.overview-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.item-label {
  font-size: 11px;
  color: var(--color-text-muted, #94a3b8);
  text-transform: uppercase;
}

.item-val {
  font-size: 15px;
}

.font-accent {
  color: #f1f5f9;
}

.font-price {
  color: #38bdf8;
}

.fields-list {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.field-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.06);
  border-radius: var(--radius-md, 8px);
  padding: 8px 12px;
}

.field-item.highlight-field {
  background: rgba(56, 189, 248, 0.04);
  border-color: rgba(56, 189, 248, 0.15);
}

.field-item.transfer-content-field {
  background: rgba(245, 158, 11, 0.08);
  border: 1.5px dashed rgba(245, 158, 11, 0.4);
  padding: 10px 14px;
}

.field-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.field-title {
  font-size: 12px;
  color: var(--color-text-muted, #94a3b8);
}

.field-req-badge {
  font-size: 10px;
  background: rgba(245, 158, 11, 0.2);
  color: #fbbf24;
  padding: 2px 6px;
  border-radius: 4px;
  font-weight: 700;
  text-transform: uppercase;
}

.field-val-wrap {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
}

.field-val-text {
  font-size: 14px;
  color: #f1f5f9;
}

.field-mono {
  font-family: monospace;
  font-size: 15px;
  letter-spacing: 0.5px;
  color: #f1f5f9;
}

.content-mono {
  font-size: 16px;
  font-weight: 700;
  color: #fbbf24;
}

.btn-copy {
  padding: 4px 10px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.15);
  background: rgba(255, 255, 255, 0.06);
  color: #cbd5e1;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
  white-space: nowrap;
}

.btn-copy:hover {
  background: rgba(255, 255, 255, 0.12);
  color: #ffffff;
}

.btn-copy.copied {
  background: rgba(16, 185, 129, 0.2);
  border-color: rgba(16, 185, 129, 0.4);
  color: #34d399;
}

.btn-copy-primary {
  background: rgba(56, 189, 248, 0.15);
  border-color: rgba(56, 189, 248, 0.3);
  color: #38bdf8;
  font-weight: 700;
}

.btn-copy-primary:hover {
  background: rgba(56, 189, 248, 0.25);
  color: #ffffff;
}

.notice-card {
  display: flex;
  gap: var(--spacing-sm);
  background: rgba(15, 23, 42, 0.7);
  border-left: 3px solid #38bdf8;
  border-radius: 4px;
  padding: 8px 12px;
}

.notice-icon {
  font-size: 14px;
  color: #38bdf8;
  margin-top: 1px;
}

.notice-text {
  font-size: 12px;
  color: #94a3b8;
  line-height: 1.4;
  margin: 0;
}

.notice-text strong {
  color: #f1f5f9;
}

.modal-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-md) var(--spacing-xl);
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(15, 23, 42, 0.6);
}

.btn-cancel-order {
  background: transparent;
  border: 1px solid rgba(239, 68, 68, 0.3);
  color: #f87171;
  padding: 8px 14px;
  border-radius: var(--radius-md, 8px);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-cancel-order:hover:not(:disabled) {
  background: rgba(239, 68, 68, 0.1);
  border-color: #ef4444;
}

.footer-right-actions {
  display: flex;
  align-items: center;
  gap: var(--spacing-md);
}

.btn-close-secondary {
  padding: 8px 16px;
  border-radius: var(--radius-md, 8px);
  border: 1px solid rgba(255, 255, 255, 0.15);
  background: transparent;
  color: var(--color-text-muted, #94a3b8);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-close-secondary:hover {
  background: rgba(255, 255, 255, 0.08);
  color: #ffffff;
}

.btn-transferred {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 9px 20px;
  border-radius: var(--radius-md, 8px);
  border: none;
  background: linear-gradient(135deg, #059669 0%, #10b981 100%);
  color: #ffffff;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.2s ease;
  box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
}

.btn-transferred:hover:not(:disabled) {
  transform: translateY(-1px);
  box-shadow: 0 6px 16px rgba(16, 185, 129, 0.4);
}

.btn-transferred:disabled {
  opacity: 0.5;
  cursor: not-allowed;
  transform: none;
}

.awaiting-label {
  font-size: 13px;
  color: #38bdf8;
  font-weight: 600;
}

.paid-label {
  font-size: 13px;
  color: #34d399;
  font-weight: 700;
}

.btn-spinner {
  width: 14px;
  height: 14px;
  border: 2px solid rgba(255, 255, 255, 0.3);
  border-top-color: #ffffff;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to { transform: rotate(360deg); }
}
</style>
