<script setup lang="ts">
import { ref, watch } from 'vue'
import type { TopUpPackage } from '@/types/wallet'

const props = defineProps<{
  isOpen: boolean
  selectedPackage: TopUpPackage | null
  isLoading?: boolean
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'agree'): void
}>()

const isChecked = ref(false)

// Reset checkbox whenever modal opens
watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      isChecked.value = false
    }
  }
)

function handleClose() {
  emit('close')
}

function handleConfirm() {
  if (!isChecked.value || props.isLoading) return
  emit('agree')
}

function formatVND(amount: number): string {
  return amount.toLocaleString('vi-VN') + 'đ'
}
</script>

<template>
  <div
    v-if="isOpen"
    class="modal-backdrop"
    role="dialog"
    aria-modal="true"
    aria-labelledby="policy-modal-title"
    @click.self="handleClose"
  >
    <div class="modal-card">
      <!-- Modal Header -->
      <div class="modal-header">
        <div class="header-icon-wrap" aria-hidden="true">
          <span class="header-icon"><i class="fa-solid fa-file-contract" aria-hidden="true"></i></span>
        </div>
        <div class="header-text-wrap">
          <h3 id="policy-modal-title" class="modal-title">CHÍNH SÁCH THANH TOÁN BLUE TOON</h3>
          <p class="modal-subtitle">Vui lòng đọc kỹ các quy định trước khi thực hiện giao dịch.</p>
        </div>
        <button
          type="button"
          class="modal-close-btn"
          aria-label="Đóng cửa sổ chính sách"
          :disabled="isLoading"
          @click="handleClose"
        >
          <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
      </div>

      <!-- Selected Package Bar -->
      <div v-if="selectedPackage" class="package-summary-strip">
        <div class="summary-coin-badge">
          <span><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ selectedPackage.coins }} Coin</span>
        </div>
        <div class="summary-price-badge">
          <span class="label">Số tiền cần thanh toán:</span>
          <strong class="price">{{ formatVND(selectedPackage.final_price) }}</strong>
        </div>
      </div>

      <!-- Modal Body (Policy Rules) -->
      <div class="modal-body policy-content-scroll">
        <div class="rules-list">
          <div class="rule-item">
            <span class="rule-num">1</span>
            <div class="rule-text">
              Người dùng bắt buộc chuyển khoản <strong>CHÍNH XÁC</strong> số tiền được hiển thị trên đơn hàng.
            </div>
          </div>

          <div class="rule-item">
            <span class="rule-num">2</span>
            <div class="rule-text">
              Nội dung chuyển khoản phải <strong>chính xác tuyệt đối</strong> theo thông tin hệ thống cung cấp (bao gồm mã giao dịch duy nhất).
            </div>
          </div>

          <div class="rule-item">
            <span class="rule-num">3</span>
            <div class="rule-text">
              Không tự ý thay đổi số tiền, nội dung chuyển khoản hoặc thông tin người nhận tiền.
            </div>
          </div>

          <div class="rule-item alert-rule">
            <span class="rule-num">4</span>
            <div class="rule-text">
              Giao dịch chuyển sai số tiền hoặc sai nội dung có thể không được hệ thống ghi nhận tự động và cần thời gian kiểm tra xử lý.
            </div>
          </div>

          <div class="rule-item alert-rule">
            <span class="rule-num">5</span>
            <div class="rule-text">
              Theo chính sách của BlueToon, khoản tiền chuyển sai không được tự động quy đổi thành Coin hoặc tự động hoàn trả.
            </div>
          </div>

          <div class="rule-item">
            <span class="rule-num">6</span>
            <div class="rule-text">
              Người dùng có trách nhiệm kiểm tra kỹ toàn bộ thông tin tài khoản và số tiền trước khi xác nhận chuyển khoản tại ứng dụng ngân hàng.
            </div>
          </div>

          <div class="rule-item">
            <span class="rule-num">7</span>
            <div class="rule-text">
              Sau khi chuyển khoản thành công, giao dịch sẽ được tiếp nhận và xử lý. Coin được cộng vào ví tài khoản trong thời gian xử lý tối đa <strong>24 giờ</strong>.
            </div>
          </div>
        </div>

        <!-- Agreement Checkbox -->
        <label class="agreement-checkbox-card" :class="{ 'is-checked': isChecked }">
          <input
            v-model="isChecked"
            type="checkbox"
            class="checkbox-input"
            :disabled="isLoading"
          />
          <span class="checkbox-custom"></span>
          <span class="checkbox-label">
            Tôi đã đọc, hiểu và đồng ý với toàn bộ <strong>Chính sách thanh toán của BlueToon</strong>.
          </span>
        </label>
      </div>

      <!-- Modal Footer -->
      <div class="modal-footer">
        <button
          type="button"
          class="btn-cancel"
          :disabled="isLoading"
          @click="handleClose"
        >
          Hủy
        </button>

        <button
          type="button"
          class="btn-agree-continue"
          :disabled="!isChecked || isLoading"
          @click="handleConfirm"
        >
          <span v-if="isLoading" class="btn-spinner" aria-hidden="true"></span>
          <span>{{ isLoading ? 'Đang tạo đơn...' : 'Đồng ý & Tiếp tục' }}</span>
          <span v-if="!isLoading" class="btn-arrow" aria-hidden="true"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop {
  position: fixed;
  inset: 0;
  background-color: rgba(11, 15, 25, 0.85);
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
  border-radius: var(--radius-lg, 14px);
  width: 100%;
  max-width: 620px;
  max-height: 90vh;
  display: flex;
  flex-direction: column;
  box-shadow: 0 20px 40px rgba(0, 0, 0, 0.5), 0 0 30px rgba(56, 189, 248, 0.1);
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
  gap: var(--spacing-md);
  padding: var(--spacing-lg) var(--spacing-xl);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(15, 23, 42, 0.6);
}

.header-icon-wrap {
  width: 44px;
  height: 44px;
  border-radius: var(--radius-md, 10px);
  background: rgba(56, 189, 248, 0.15);
  border: 1px solid rgba(56, 189, 248, 0.3);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 22px;
  flex-shrink: 0;
}

.header-text-wrap {
  flex: 1;
}

.modal-title {
  margin: 0;
  font-size: var(--font-size-md, 16px);
  font-weight: 700;
  color: #38bdf8;
  letter-spacing: 0.5px;
}

.modal-subtitle {
  margin: 2px 0 0;
  font-size: var(--font-size-xs, 12px);
  color: var(--color-text-muted, #94a3b8);
}

.modal-close-btn {
  background: transparent;
  border: none;
  color: var(--color-text-muted, #94a3b8);
  font-size: 18px;
  cursor: pointer;
  padding: 6px;
  border-radius: var(--radius-sm, 6px);
  display: flex;
  align-items: center;
  justify-content: center;
  transition: all 0.2s ease;
}

.modal-close-btn:hover:not(:disabled) {
  color: #ffffff;
  background: rgba(255, 255, 255, 0.1);
}

.package-summary-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-sm) var(--spacing-xl);
  background: rgba(56, 189, 248, 0.08);
  border-bottom: 1px solid rgba(56, 189, 248, 0.15);
}

.summary-coin-badge {
  font-weight: 700;
  color: #f1f5f9;
  font-size: var(--font-size-sm, 14px);
}

.summary-price-badge {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  font-size: var(--font-size-sm, 14px);
}

.summary-price-badge .label {
  color: var(--color-text-muted, #94a3b8);
}

.summary-price-badge .price {
  color: #38bdf8;
  font-weight: 700;
}

.modal-body {
  padding: var(--spacing-lg) var(--spacing-xl);
  overflow-y: auto;
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.rules-list {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.rule-item {
  display: flex;
  align-items: flex-start;
  gap: var(--spacing-md);
  padding: var(--spacing-sm) var(--spacing-md);
  border-radius: var(--radius-md, 8px);
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.05);
}

.rule-item.alert-rule {
  background: rgba(239, 68, 68, 0.08);
  border-color: rgba(239, 68, 68, 0.25);
}

.rule-item.alert-rule .rule-num {
  background: rgba(239, 68, 68, 0.2);
  color: #fca5a5;
  border-color: rgba(239, 68, 68, 0.4);
}

.rule-num {
  width: 24px;
  height: 24px;
  border-radius: 50%;
  background: rgba(56, 189, 248, 0.15);
  border: 1px solid rgba(56, 189, 248, 0.3);
  color: #38bdf8;
  font-size: 12px;
  font-weight: 700;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  margin-top: 1px;
}

.rule-text {
  font-size: var(--font-size-sm, 13px);
  color: #e2e8f0;
  line-height: 1.5;
}

.rule-text strong {
  color: #ffffff;
}

.agreement-checkbox-card {
  display: flex;
  align-items: flex-start;
  gap: var(--spacing-md);
  padding: var(--spacing-md);
  border-radius: var(--radius-md, 8px);
  background: rgba(15, 23, 42, 0.8);
  border: 1.5px solid rgba(255, 255, 255, 0.15);
  cursor: pointer;
  transition: all 0.2s ease;
  margin-top: var(--spacing-xs);
}

.agreement-checkbox-card:hover {
  border-color: rgba(56, 189, 248, 0.4);
  background: rgba(15, 23, 42, 0.95);
}

.agreement-checkbox-card.is-checked {
  border-color: #38bdf8;
  background: rgba(56, 189, 248, 0.08);
}

.checkbox-input {
  position: absolute;
  opacity: 0;
  width: 0;
  height: 0;
}

.checkbox-custom {
  width: 20px;
  height: 20px;
  border-radius: 4px;
  border: 2px solid rgba(255, 255, 255, 0.3);
  background: rgba(0, 0, 0, 0.3);
  display: inline-block;
  flex-shrink: 0;
  position: relative;
  transition: all 0.2s ease;
  margin-top: 2px;
}

.agreement-checkbox-card:hover .checkbox-custom {
  border-color: #38bdf8;
}

.agreement-checkbox-card.is-checked .checkbox-custom {
  background: #38bdf8;
  border-color: #38bdf8;
}

.agreement-checkbox-card.is-checked .checkbox-custom::after {
  content: '';
  position: absolute;
  left: 6px;
  top: 2px;
  width: 5px;
  height: 10px;
  border: solid #0f172a;
  border-width: 0 2px 2px 0;
  transform: rotate(45deg);
}

.checkbox-label {
  font-size: var(--font-size-sm, 13px);
  color: #f1f5f9;
  line-height: 1.5;
  user-select: none;
}

.checkbox-label strong {
  color: #38bdf8;
}

.modal-footer {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--spacing-md);
  padding: var(--spacing-md) var(--spacing-xl);
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(15, 23, 42, 0.6);
}

.btn-cancel {
  padding: 10px 18px;
  border-radius: var(--radius-md, 8px);
  border: 1px solid rgba(255, 255, 255, 0.15);
  background: transparent;
  color: var(--color-text-muted, #94a3b8);
  font-size: var(--font-size-sm, 13px);
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-cancel:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.08);
  color: #ffffff;
}

.btn-agree-continue {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-xs);
  padding: 10px 22px;
  border-radius: var(--radius-md, 8px);
  border: none;
  background: linear-gradient(135deg, #0284c7 0%, #38bdf8 100%);
  color: #0f172a;
  font-size: var(--font-size-sm, 14px);
  font-weight: 700;
  cursor: pointer;
  transition: all 0.2s ease;
  box-shadow: 0 4px 14px rgba(56, 189, 248, 0.3);
}

.btn-agree-continue:hover:not(:disabled) {
  transform: translateY(-1px);
  box-shadow: 0 6px 18px rgba(56, 189, 248, 0.4);
}

.btn-agree-continue:disabled {
  opacity: 0.45;
  cursor: not-allowed;
  box-shadow: none;
  transform: none;
}

.btn-spinner {
  width: 16px;
  height: 16px;
  border: 2px solid rgba(15, 23, 42, 0.3);
  border-top-color: #0f172a;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to { transform: rotate(360deg); }
}

.btn-arrow {
  font-size: 16px;
  transition: transform 0.2s ease;
}

.btn-agree-continue:hover:not(:disabled) .btn-arrow {
  transform: translateX(3px);
}
</style>
