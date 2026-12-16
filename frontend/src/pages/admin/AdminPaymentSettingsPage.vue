<script setup lang="ts">
import { ref, onMounted } from 'vue'
import AdminLayout from '@/layouts/AdminLayout.vue'
import { CoinPaymentService } from '@/services/coinPaymentService'
import type { CoinPaymentSetting } from '@/types/payment'
import { getErrorMessage } from '@/services/httpClient'

// Form State
const settings = ref<CoinPaymentSetting | null>(null)
const isLoading = ref(false)
const isSaving = ref(false)
const isSendingTest = ref(false)
const successMessage = ref<string | null>(null)
const errorMessage = ref<string | null>(null)
const testEmailSuccess = ref<string | null>(null)
const testEmailError = ref<string | null>(null)

// Editable Form Model
const form = ref({
  bank_name: '',
  bank_bin: '',
  account_number: '',
  account_name: '',
  email_notification: '',
  email_notification_enabled: true,
  qr_expiration_minutes: 10,
  payment_notice: '',
  policy_version: 'v1.0',
  policy_content: '',
})

onMounted(async () => {
  await fetchSettings()
})

async function fetchSettings() {
  isLoading.value = true
  errorMessage.value = null

  try {
    const res = await CoinPaymentService.getPaymentSettings()
    settings.value = res.data
    form.value = {
      bank_name: res.data.bank_name || '',
      bank_bin: res.data.bank_bin || '',
      account_number: res.data.account_number || '',
      account_name: res.data.account_name || '',
      email_notification: res.data.email_notification || '',
      email_notification_enabled: res.data.email_notification_enabled ?? true,
      qr_expiration_minutes: res.data.qr_expiration_minutes || 10,
      payment_notice: res.data.payment_notice || '',
      policy_version: res.data.policy_version || 'v1.0',
      policy_content: res.data.policy_content || '',
    }
  } catch (err) {
    errorMessage.value = getErrorMessage(err, 'Không thể tải cấu hình thanh toán.')
  } finally {
    isLoading.value = false
  }
}

async function handleSaveSettings() {
  isSaving.value = true
  errorMessage.value = null
  successMessage.value = null

  if (!form.value.bank_name.trim()) {
    errorMessage.value = 'Tên ngân hàng không được để trống.'
    isSaving.value = false
    return
  }

  if (!form.value.account_number.trim()) {
    errorMessage.value = 'Số tài khoản không được để trống.'
    isSaving.value = false
    return
  }

  if (!form.value.account_name.trim()) {
    errorMessage.value = 'Tên chủ tài khoản không được để trống.'
    isSaving.value = false
    return
  }

  try {
    const res = await CoinPaymentService.updatePaymentSettings({
      ...form.value,
      account_name: form.value.account_name.toUpperCase().trim(),
    })
    settings.value = res.data
    successMessage.value = 'Đã lưu cấu hình thanh toán và tài khoản ngân hàng thành công!'
  } catch (err) {
    errorMessage.value = getErrorMessage(err, 'Lưu cấu hình thất bại.')
  } finally {
    isSaving.value = false
  }
}

async function handleSendTestEmail() {
  const targetEmail = form.value.email_notification.trim()
  if (!targetEmail) {
    testEmailError.value = 'Vui lòng nhập địa chỉ email nhận thông báo trước khi gửi thử nghiệm.'
    return
  }

  isSendingTest.value = true
  testEmailError.value = null
  testEmailSuccess.value = null

  try {
    await CoinPaymentService.sendTestEmail(targetEmail)
    testEmailSuccess.value = `Đã gửi email thử nghiệm thành công tới '${targetEmail}'! Vui lòng kiểm tra hộp thư.`
  } catch (err) {
    testEmailError.value = getErrorMessage(err, 'Gửi email thử nghiệm thất bại. Vui lòng kiểm tra cấu hình Mail.')
  } finally {
    isSendingTest.value = false
  }
}
</script>

<template>
  <AdminLayout>
    <div class="admin-settings-page">
      <!-- Header -->
      <header class="page-header">
        <div>
          <h1 class="page-title">Cấu hình Thanh toán & Thông báo</h1>
          <p class="page-desc">
            Quản lý tài khoản ngân hàng nhận tiền chuyển khoản, tạo mã VietQR và email thông báo khi có đơn mới.
          </p>
        </div>
      </header>

      <!-- Feedback Messages -->
      <div v-if="successMessage" class="alert-box alert-success" role="status">
        <span class="alert-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
        <span>{{ successMessage }}</span>
        <button type="button" class="btn-close-alert" @click="successMessage = null"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>

      <div v-if="errorMessage" class="alert-box alert-error" role="alert">
        <span class="alert-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span>{{ errorMessage }}</span>
        <button type="button" class="btn-close-alert" @click="errorMessage = null"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>

      <!-- Loading skeleton -->
      <div v-if="isLoading" class="loading-card" aria-busy="true">
        <div class="spinner"></div>
        <p>Đang tải cấu hình thanh toán...</p>
      </div>

      <form v-else class="settings-form" @submit.prevent="handleSaveSettings">
        <!-- Section 1: Tài khoản ngân hàng nhận tiền -->
        <section class="form-section-card">
          <h2 class="section-title">
            <span class="section-icon"><i class="fa-solid fa-building-columns" aria-hidden="true"></i></span>
            <span>Tài khoản Ngân hàng nhận tiền (VietQR)</span>
          </h2>
          <p class="section-subtitle">
            Thông tin tài khoản được sử dụng để tự động sinh mã QR động và nội dung chuyển khoản cho từng đơn hàng.
          </p>

          <div class="form-grid">
            <div class="form-group">
              <label class="form-label" for="bank_name">Tên ngân hàng <span class="text-danger">*</span></label>
              <input
                id="bank_name"
                v-model="form.bank_name"
                type="text"
                class="form-input"
                placeholder="VD: MBBank (Ngân hàng Quân đội), Vietcombank..."
                required
              />
            </div>

            <div class="form-group">
              <label class="form-label" for="bank_bin">Mã BIN ngân hàng (Napas) <span class="text-danger">*</span></label>
              <input
                id="bank_bin"
                v-model="form.bank_bin"
                type="text"
                class="form-input font-mono"
                placeholder="VD: 970422 (MB), 970436 (VCB)..."
                required
              />
              <span class="field-hint">Mã BIN chuẩn VietQR để sinh ảnh mã QR chính xác.</span>
            </div>

            <div class="form-group">
              <label class="form-label" for="account_number">Số tài khoản thụ hưởng <span class="text-danger">*</span></label>
              <input
                id="account_number"
                v-model="form.account_number"
                type="text"
                class="form-input font-mono"
                placeholder="VD: 0383389807"
                required
              />
            </div>

            <div class="form-group">
              <label class="form-label" for="account_name">Tên chủ tài khoản <span class="text-danger">*</span></label>
              <input
                id="account_name"
                v-model="form.account_name"
                type="text"
                class="form-input text-uppercase font-bold"
                placeholder="VD: PHAM VIET DUC"
                required
              />
              <span class="field-hint">Chữ in hoa, không dấu tiếng Việt.</span>
            </div>

            <div class="form-group">
              <label class="form-label" for="qr_expiration_minutes">Thời hạn mã QR (phút) <span class="text-danger">*</span></label>
              <input
                id="qr_expiration_minutes"
                v-model.number="form.qr_expiration_minutes"
                type="number"
                min="5"
                max="120"
                class="form-input"
                required
              />
              <span class="field-hint">Thời gian đếm ngược trên giao diện thanh toán (mặc định 10 phút).</span>
            </div>

            <div class="form-group full-width">
              <label class="form-label" for="payment_notice">Thông báo / Ghi chú thanh toán</label>
              <input
                id="payment_notice"
                v-model="form.payment_notice"
                type="text"
                class="form-input"
                placeholder="VD: Chuyển khoản chính xác số tiền và nội dung để hệ thống ghi nhận nhanh."
              />
            </div>
          </div>
        </section>

        <!-- Section 2: Email nhận thông báo đơn hàng mới -->
        <section class="form-section-card">
          <h2 class="section-title">
            <span class="section-icon"><i class="fa-solid fa-envelope" aria-hidden="true"></i></span>
            <span>Email nhận thông báo Đơn nạp Coin mới</span>
          </h2>
          <p class="section-subtitle">
            Hệ thống gửi email tự động thông báo ngay khi có người đọc tạo đơn nạp Coin mới. Không hardcode email.
          </p>

          <div class="email-config-grid">
            <div class="form-group">
              <label class="form-label" for="email_notification">Địa chỉ Email nhận thông báo</label>
              <input
                id="email_notification"
                v-model="form.email_notification"
                type="email"
                class="form-input"
                placeholder="admin@bluetoon.com, finance@bluetoon.com..."
              />
            </div>

            <div class="toggle-group">
              <label class="toggle-label" for="email_toggle">Trạng thái thông báo</label>
              <label class="toggle-switch">
                <input
                  id="email_toggle"
                  v-model="form.email_notification_enabled"
                  type="checkbox"
                />
                <span class="slider"></span>
                <span class="toggle-text">
                  {{ form.email_notification_enabled ? 'Đang BẬT thông báo email' : 'Đang TẮT thông báo email' }}
                </span>
              </label>
            </div>
          </div>

          <!-- Test Email Box -->
          <div class="test-email-box">
            <div class="test-email-desc">
              <strong>Kiểm tra gửi thử nghiệm:</strong> Bấm nút để gửi 1 email thử nghiệm tới địa chỉ đã cấu hình ở trên.
            </div>
            <button
              type="button"
              class="btn-test-email"
              :disabled="isSendingTest || !form.email_notification.trim()"
              @click="handleSendTestEmail"
            >
              <span v-if="isSendingTest" class="spinner-sm"></span>
              <span>{{ isSendingTest ? 'Đang gửi...' : 'Gửi email kiểm tra' }}</span>
            </button>
          </div>

          <div v-if="testEmailSuccess" class="alert-box alert-success mt-sm">
            <i class="fa-solid fa-check" aria-hidden="true"></i> {{ testEmailSuccess }}
          </div>
          <div v-if="testEmailError" class="alert-box alert-error mt-sm">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ testEmailError }}
          </div>
        </section>

        <!-- Section 3: Chính sách thanh toán bắt buộc -->
        <section class="form-section-card">
          <h2 class="section-title">
            <span class="section-icon"><i class="fa-solid fa-file-contract" aria-hidden="true"></i></span>
            <span>Chính sách thanh toán BlueToon</span>
          </h2>
          <p class="section-subtitle">
            Nội dung hiển thị trên Popup bắt buộc người dùng phải xác nhận đồng ý trước khi tạo mã QR nạp Coin.
          </p>

          <div class="form-group">
            <label class="form-label" for="policy_version">Phiên bản chính sách <span class="text-danger">*</span></label>
            <input
              id="policy_version"
              v-model="form.policy_version"
              type="text"
              class="form-input font-mono"
              placeholder="VD: v1.0, v1.1..."
              required
            />
          </div>

          <div class="form-group mt-sm">
            <label class="form-label" for="policy_content">Nội dung 7 điều khoản chính sách <span class="text-danger">*</span></label>
            <textarea
              id="policy_content"
              v-model="form.policy_content"
              rows="8"
              class="form-textarea"
              required
            ></textarea>
          </div>
        </section>

        <!-- Submit Button Bar -->
        <div class="form-submit-bar">
          <button
            type="submit"
            class="btn-save-settings"
            :disabled="isSaving"
          >
            <span v-if="isSaving" class="spinner-sm"></span>
            <span>{{ isSaving ? 'Đang lưu cấu hình...' : 'LƯU CẤU HÌNH THANH TOÁN' }}</span>
          </button>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>

<style scoped>
.admin-settings-page {
  padding: var(--spacing-xl);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-lg);
  max-width: 960px;
}

.page-header {
  margin-bottom: var(--spacing-xs);
}

.page-title {
  font-size: var(--font-size-2xl, 24px);
  font-weight: 800;
  color: #f1f5f9;
  margin: 0;
}

.page-desc {
  font-size: var(--font-size-sm, 14px);
  color: var(--color-text-muted, #94a3b8);
  margin: 4px 0 0;
}

.alert-box {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  padding: 12px 18px;
  border-radius: var(--radius-md, 8px);
  font-size: 14px;
}

.alert-success {
  background: rgba(16, 185, 129, 0.12);
  border: 1px solid rgba(16, 185, 129, 0.3);
  color: #34d399;
}

.alert-error {
  background: rgba(239, 68, 68, 0.12);
  border: 1px solid rgba(239, 68, 68, 0.3);
  color: #fca5a5;
}

.btn-close-alert {
  margin-left: auto;
  background: transparent;
  border: none;
  color: inherit;
  cursor: pointer;
  font-size: 14px;
}

.loading-card {
  padding: var(--spacing-3xl);
  text-align: center;
  color: #94a3b8;
}

.settings-form {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xl);
}

.form-section-card {
  background: var(--color-bg-card, #151e32);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: var(--radius-lg, 12px);
  padding: var(--spacing-xl);
}

.section-title {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  font-size: 16px;
  font-weight: 700;
  color: #38bdf8;
  margin: 0;
}

.section-icon {
  font-size: 20px;
}

.section-subtitle {
  font-size: 13px;
  color: var(--color-text-muted, #94a3b8);
  margin: 4px 0 var(--spacing-lg);
}

.form-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-md);
}

@media (max-width: 640px) {
  .form-grid {
    grid-template-columns: 1fr;
  }
}

.full-width {
  grid-column: 1 / -1;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.form-label {
  font-size: 12px;
  font-weight: 600;
  color: #cbd5e1;
}

.form-input,
.form-textarea {
  background: rgba(15, 23, 42, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: var(--radius-md, 8px);
  color: #f1f5f9;
  font-size: 13px;
  padding: 10px 14px;
  transition: all 0.2s ease;
  width: 100%;
}

.form-input:focus,
.form-textarea:focus {
  border-color: #38bdf8;
  outline: none;
  box-shadow: 0 0 0 2px rgba(56, 189, 248, 0.2);
}

.field-hint {
  font-size: 11px;
  color: #64748b;
}

.font-mono { font-family: monospace; }
.font-bold { font-weight: 700; }
.text-uppercase { text-transform: uppercase; }
.text-danger { color: #f87171; }

.email-config-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-md);
  align-items: center;
}

@media (max-width: 640px) {
  .email-config-grid {
    grid-template-columns: 1fr;
  }
}

.toggle-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.toggle-label {
  font-size: 12px;
  font-weight: 600;
  color: #cbd5e1;
}

.toggle-switch {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-sm);
  cursor: pointer;
  user-select: none;
}

.toggle-switch input {
  opacity: 0;
  width: 0;
  height: 0;
  position: absolute;
}

.slider {
  position: relative;
  display: inline-block;
  width: 44px;
  height: 24px;
  background-color: rgba(255, 255, 255, 0.2);
  border-radius: 9999px;
  transition: 0.3s;
}

.slider::before {
  position: absolute;
  content: "";
  height: 18px;
  width: 18px;
  left: 3px;
  bottom: 3px;
  background-color: white;
  border-radius: 50%;
  transition: 0.3s;
}

.toggle-switch input:checked + .slider {
  background-color: #10b981;
}

.toggle-switch input:checked + .slider::before {
  transform: translateX(20px);
}

.toggle-text {
  font-size: 13px;
  font-weight: 600;
  color: #f1f5f9;
}

.test-email-box {
  margin-top: var(--spacing-md);
  padding: 12px 16px;
  background: rgba(15, 23, 42, 0.6);
  border: 1px dashed rgba(255, 255, 255, 0.15);
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--spacing-md);
}

.test-email-desc {
  font-size: 13px;
  color: #cbd5e1;
}

.btn-test-email {
  padding: 8px 16px;
  border-radius: 8px;
  border: 1px solid rgba(56, 189, 248, 0.3);
  background: rgba(56, 189, 248, 0.1);
  color: #38bdf8;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.btn-test-email:hover:not(:disabled) {
  background: rgba(56, 189, 248, 0.2);
  color: #ffffff;
}

.btn-test-email:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.form-submit-bar {
  display: flex;
  justify-content: flex-end;
  padding: var(--spacing-md) 0;
}

.btn-save-settings {
  padding: 12px 28px;
  border-radius: 8px;
  border: none;
  background: linear-gradient(135deg, #0284c7 0%, #38bdf8 100%);
  color: #0f172a;
  font-size: 14px;
  font-weight: 800;
  cursor: pointer;
  transition: all 0.2s ease;
  box-shadow: 0 4px 14px rgba(56, 189, 248, 0.3);
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.btn-save-settings:hover:not(:disabled) {
  transform: translateY(-1px);
  box-shadow: 0 6px 18px rgba(56, 189, 248, 0.4);
}

.btn-save-settings:disabled {
  opacity: 0.5;
  cursor: not-allowed;
  transform: none;
}

.spinner-sm {
  width: 14px;
  height: 14px;
  border: 2px solid rgba(15, 23, 42, 0.3);
  border-top-color: #0f172a;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

.mt-sm { margin-top: 10px; }

@keyframes spin {
  to { transform: rotate(360deg); }
}
</style>
