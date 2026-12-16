<script setup lang="ts">
import { ref } from 'vue'
import ConfirmModal from '@/components/common/ConfirmModal.vue'
import PrivateQrPreview from './PrivateQrPreview.vue'
import type { CreatorBankAccountSummary } from '@/types/withdrawal'

defineProps<{
  accounts: CreatorBankAccountSummary[]
  isLoading: boolean
  error: string | null
  busyAccountId: number | null
}>()

const emit = defineEmits<{
  (e: 'retry'): void
  (e: 'add'): void
  (e: 'edit', account: CreatorBankAccountSummary): void
  (e: 'set-default', account: CreatorBankAccountSummary): void
  (e: 'delete', account: CreatorBankAccountSummary): void
}>()

const qrPreviewAccount = ref<CreatorBankAccountSummary | null>(null)
const pendingDeleteAccount = ref<CreatorBankAccountSummary | null>(null)

function confirmDelete() {
  if (!pendingDeleteAccount.value) return
  emit('delete', pendingDeleteAccount.value)
  pendingDeleteAccount.value = null
}
</script>

<template>
  <section class="bank-section" aria-label="Quản lý tài khoản ngân hàng nhận tiền">
    <div class="section-header">
      <div>
        <h2 class="section-title">Tài khoản ngân hàng nhận tiền</h2>
        <p class="section-subtitle">
          Số tài khoản được mã hóa và chỉ hiển thị dạng che bớt trong danh sách. Mọi yêu cầu rút tiền đã tạo sẽ giữ nguyên snapshot ngân hàng tại thời điểm gửi.
        </p>
      </div>
      <button type="button" class="btn-add-bank" @click="emit('add')">
        <span>＋</span>
        <span>Thêm tài khoản</span>
      </button>
    </div>

    <div v-if="error" class="alert-box alert-error" role="alert">
      <span><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ error }}</span>
      <button type="button" class="btn-retry" @click="emit('retry')">Thử lại</button>
    </div>

    <div v-if="isLoading && accounts.length === 0" class="bank-grid">
      <div v-for="i in 2" :key="i" class="bank-card skeleton-bank"></div>
    </div>

    <div v-else-if="!error && accounts.length === 0" class="empty-box">
      <div class="empty-icon" aria-hidden="true"><i class="fa-solid fa-building-columns" aria-hidden="true"></i></div>
      <p class="empty-title">Chưa có tài khoản ngân hàng nào</p>
      <p class="empty-desc">
        Thêm tài khoản ngân hàng của bạn để nhận tiền khi gửi yêu cầu rút doanh thu sáng tác.
      </p>
      <button type="button" class="btn-add-bank" @click="emit('add')">Thêm tài khoản đầu tiên</button>
    </div>

    <div v-else-if="accounts.length > 0" class="bank-grid">
      <article
        v-for="account in accounts"
        :key="account.id"
        class="bank-card"
        :class="{ 'is-default': account.is_default }"
      >
        <div class="bank-card-top">
          <div class="bank-identity">
            <span class="bank-name">{{ account.bank_name }}</span>
            <span v-if="account.bank_code" class="bank-code">{{ account.bank_code }}</span>
          </div>
          <span v-if="account.is_default" class="default-badge">Mặc định</span>
        </div>

        <div class="bank-details">
          <div class="detail-row">
            <span class="detail-label">Chủ tài khoản</span>
            <strong class="detail-value">{{ account.account_holder_name }}</strong>
          </div>
          <div class="detail-row">
            <span class="detail-label">Số tài khoản</span>
            <code class="masked-number">{{ account.account_number_masked }}</code>
          </div>
          <div v-if="account.branch" class="detail-row">
            <span class="detail-label">Chi nhánh</span>
            <span class="detail-value">{{ account.branch }}</span>
          </div>
        </div>

        <div class="bank-actions">
          <button
            v-if="account.has_qr_image && account.qr_image_url"
            type="button"
            class="btn-action"
            @click="qrPreviewAccount = account"
          >
            Xem QR
          </button>

          <button
            v-if="!account.is_default"
            type="button"
            class="btn-action btn-action-primary"
            :disabled="busyAccountId === account.id"
            @click="emit('set-default', account)"
          >
            {{ busyAccountId === account.id ? 'Đang lưu...' : 'Đặt mặc định' }}
          </button>

          <button
            type="button"
            class="btn-action"
            :disabled="busyAccountId === account.id"
            @click="emit('edit', account)"
          >
            Chỉnh sửa
          </button>

          <button
            type="button"
            class="btn-action btn-action-danger"
            :disabled="busyAccountId === account.id"
            @click="pendingDeleteAccount = account"
          >
            Xóa
          </button>
        </div>
      </article>
    </div>

    <!-- Private QR Preview Modal -->
    <Teleport to="body">
      <div
        v-if="qrPreviewAccount"
        class="qr-modal-backdrop"
        role="dialog"
        aria-modal="true"
        aria-label="Xem ảnh QR tài khoản ngân hàng"
        @click.self="qrPreviewAccount = null"
      >
        <div class="qr-modal-card">
          <div class="qr-modal-header">
            <div>
              <h3 class="qr-modal-title">Mã QR — {{ qrPreviewAccount.bank_name }}</h3>
              <p class="qr-modal-sub">
                {{ qrPreviewAccount.account_holder_name }} · {{ qrPreviewAccount.account_number_masked }}
              </p>
            </div>
            <button
              type="button"
              class="btn-close-modal"
              aria-label="Đóng"
              @click="qrPreviewAccount = null"
            >
              <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
          </div>
          <PrivateQrPreview
            :qr-url="qrPreviewAccount.qr_image_url"
            :alt="`Mã QR ${qrPreviewAccount.bank_name}`"
          />
        </div>
      </div>
    </Teleport>

    <!-- Delete Confirmation Modal -->
    <ConfirmModal
      :is-open="Boolean(pendingDeleteAccount)"
      type="danger"
      title="Xác nhận xóa tài khoản ngân hàng"
      :message="
        pendingDeleteAccount
          ? `Bạn có chắc muốn xóa tài khoản ${pendingDeleteAccount.bank_name} (${pendingDeleteAccount.account_number_masked})? Các yêu cầu rút tiền đã tạo trước đó vẫn giữ nguyên bản lưu (snapshot) thông tin ngân hàng và ảnh QR ban đầu.`
          : ''
      "
      confirm-text="Xóa tài khoản"
      cancel-text="Giữ lại"
      :is-loading="pendingDeleteAccount ? busyAccountId === pendingDeleteAccount.id : false"
      @confirm="confirmDelete"
      @close="pendingDeleteAccount = null"
    />
  </section>
</template>

<style scoped>
.bank-section {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.section-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-md);
  flex-wrap: wrap;
}

.section-title {
  margin: 0 0 4px;
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-primary);
}

.section-subtitle {
  margin: 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
  max-width: 680px;
}

.btn-add-bank {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 9px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-accent);
  background-color: var(--color-primary-soft);
  color: var(--color-primary);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
  transition: background-color var(--transition-fast);
}

.btn-add-bank:hover {
  background-color: var(--color-primary-glow);
}

.alert-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  padding: 12px 14px;
  border-radius: var(--radius-md);
  font-size: var(--font-size-sm);
}

.alert-error {
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
}

.btn-retry {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid currentColor;
  background: transparent;
  color: inherit;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.empty-box {
  background-color: var(--color-bg-surface);
  border: 1px dashed var(--color-border-subtle);
  border-radius: var(--radius-md);
  padding: var(--spacing-xl) var(--spacing-md);
  text-align: center;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--spacing-xs);
}

.empty-icon {
  font-size: 32px;
}

.empty-title {
  margin: 0;
  font-size: var(--font-size-base);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-primary);
}

.empty-desc {
  margin: 0 0 var(--spacing-xs);
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
}

.bank-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-md);
}

.bank-card {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.bank-card.is-default {
  border-color: rgba(56, 189, 248, 0.45);
  box-shadow: 0 0 0 1px rgba(56, 189, 248, 0.15);
}

.skeleton-bank {
  min-height: 150px;
  background-color: var(--color-bg-elevated);
  opacity: 0.5;
}

.bank-card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.bank-identity {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.bank-name {
  font-size: var(--font-size-base);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
}

.bank-code {
  padding: 2px 7px;
  border-radius: var(--radius-xs);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  font-family: var(--font-family-mono);
}

.default-badge {
  padding: 3px 8px;
  border-radius: var(--radius-full);
  background-color: var(--color-primary-soft);
  color: var(--color-primary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.bank-details {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.detail-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  font-size: var(--font-size-sm);
}

.detail-label {
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
}

.detail-value {
  color: var(--color-text-primary);
  text-align: right;
}

.masked-number {
  font-family: var(--font-family-mono);
  color: var(--color-primary);
  background-color: var(--color-bg-elevated);
  padding: 2px 8px;
  border-radius: var(--radius-xs);
  font-size: var(--font-size-xs);
}

.bank-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: auto;
  padding-top: var(--spacing-xs);
  border-top: 1px solid var(--color-border);
}

.btn-action {
  padding: 6px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-medium);
  cursor: pointer;
  transition: border-color var(--transition-fast), color var(--transition-fast);
}

.btn-action:hover:not(:disabled) {
  border-color: var(--color-primary);
  color: var(--color-primary);
}

.btn-action:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.btn-action-primary {
  border-color: rgba(56, 189, 248, 0.4);
  color: var(--color-primary);
}

.btn-action-danger {
  border-color: rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
}

.btn-action-danger:hover:not(:disabled) {
  border-color: var(--color-danger);
  color: var(--color-danger);
  background-color: var(--color-danger-soft);
}

.qr-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1000;
  background-color: rgba(5, 9, 18, 0.78);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-md);
}

.qr-modal-card {
  width: 100%;
  max-width: 400px;
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-lg);
  padding: var(--spacing-lg);
  box-shadow: var(--shadow-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.qr-modal-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-sm);
}

.qr-modal-title {
  margin: 0 0 4px;
  font-size: var(--font-size-base);
  color: var(--color-text-primary);
}

.qr-modal-sub {
  margin: 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.btn-close-modal {
  background: transparent;
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-sm);
  color: var(--color-text-secondary);
  width: 30px;
  height: 30px;
  cursor: pointer;
}

.btn-close-modal:hover {
  color: var(--color-text-primary);
  border-color: var(--color-primary);
}

@media (max-width: 840px) {
  .bank-grid {
    grid-template-columns: 1fr;
  }
}
</style>
