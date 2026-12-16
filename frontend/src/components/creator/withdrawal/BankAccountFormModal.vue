<script setup lang="ts">
import { ref, watch, onUnmounted } from 'vue'
import { CreatorWithdrawalService } from '@/services/creatorWithdrawalService'
import { getValidationErrors } from '@/services/httpClient'
import { mapWithdrawalApiError, validateQrFile } from '@/utils/withdrawal'
import PrivateQrPreview from './PrivateQrPreview.vue'
import type { CreatorBankAccountSummary } from '@/types/withdrawal'

const props = defineProps<{
  isOpen: boolean
  editingAccount: CreatorBankAccountSummary | null
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'saved', message: string): void
}>()

const bankName = ref('')
const bankCode = ref('')
const accountHolderName = ref('')
const accountNumber = ref('')
const branch = ref('')
const isDefault = ref(false)
const removeQr = ref(false)
const existingQrUrl = ref<string | null>(null)
const selectedQrFile = ref<File | null>(null)
const localQrPreviewUrl = ref<string | null>(null)

const isLoadingDetail = ref(false)
const isSubmitting = ref(false)
const formError = ref<string | null>(null)
const fieldErrors = ref<Record<string, string[]>>({})
const qrClientError = ref<string | null>(null)

function clearLocalPreview() {
  if (localQrPreviewUrl.value) {
    URL.revokeObjectURL(localQrPreviewUrl.value)
    localQrPreviewUrl.value = null
  }
}

function resetForm() {
  bankName.value = ''
  bankCode.value = ''
  accountHolderName.value = ''
  accountNumber.value = ''
  branch.value = ''
  isDefault.value = false
  removeQr.value = false
  existingQrUrl.value = null
  selectedQrFile.value = null
  clearLocalPreview()
  formError.value = null
  fieldErrors.value = {}
  qrClientError.value = null
}

async function hydrateForEdit(account: CreatorBankAccountSummary) {
  resetForm()
  isLoadingDetail.value = true
  try {
    // Only fetch plaintext account_number when owner opens the edit input form
    const detail = await CreatorWithdrawalService.getBankAccountDetail(account.id)
    bankName.value = detail.bank_name
    bankCode.value = detail.bank_code || ''
    accountHolderName.value = detail.account_holder_name
    accountNumber.value = detail.account_number
    branch.value = detail.branch || ''
    isDefault.value = detail.is_default
    existingQrUrl.value = detail.has_qr_image ? detail.qr_image_url : null
  } catch (err: unknown) {
    formError.value = mapWithdrawalApiError(err, 'Không thể tải thông tin tài khoản để chỉnh sửa.')
  } finally {
    isLoadingDetail.value = false
  }
}

watch(
  () => [props.isOpen, props.editingAccount] as const,
  ([open, account]) => {
    if (!open) {
      clearLocalPreview()
      return
    }
    if (account) {
      hydrateForEdit(account)
    } else {
      resetForm()
    }
  },
  { immediate: true }
)

onUnmounted(() => {
  clearLocalPreview()
})

function handleFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0] || null
  qrClientError.value = null

  if (!file) {
    selectedQrFile.value = null
    clearLocalPreview()
    return
  }

  const err = validateQrFile(file, 2048)
  if (err) {
    qrClientError.value = err
    selectedQrFile.value = null
    clearLocalPreview()
    input.value = ''
    return
  }

  clearLocalPreview()
  selectedQrFile.value = file
  removeQr.value = false
  localQrPreviewUrl.value = URL.createObjectURL(file)
}

function handleRemoveSelectedFile() {
  selectedQrFile.value = null
  clearLocalPreview()
}

function firstError(field: string): string | null {
  return fieldErrors.value[field]?.[0] || null
}

async function handleSubmit() {
  if (isSubmitting.value || isLoadingDetail.value) return
  formError.value = null
  fieldErrors.value = {}
  qrClientError.value = null

  if (!bankName.value.trim()) {
    fieldErrors.value.bank_name = ['Vui lòng nhập tên ngân hàng.']
  }
  if (!accountHolderName.value.trim()) {
    fieldErrors.value.account_holder_name = ['Vui lòng nhập tên chủ tài khoản.']
  }
  if (accountNumber.value.replace(/[\s-]+/g, '').length < 6) {
    fieldErrors.value.account_number = ['Số tài khoản ngân hàng phải có ít nhất 6 ký tự.']
  }
  if (selectedQrFile.value) {
    const qrErr = validateQrFile(selectedQrFile.value, 2048)
    if (qrErr) {
      qrClientError.value = qrErr
    }
  }
  if (Object.keys(fieldErrors.value).length > 0 || qrClientError.value) {
    return
  }

  isSubmitting.value = true
  try {
    const payload = {
      bank_name: bankName.value.trim(),
      bank_code: bankCode.value.trim() || null,
      account_holder_name: accountHolderName.value.trim(),
      account_number: accountNumber.value.trim(),
      branch: branch.value.trim() || null,
      is_default: isDefault.value,
      qr_image: selectedQrFile.value,
      remove_qr: removeQr.value,
    }

    if (props.editingAccount) {
      await CreatorWithdrawalService.updateBankAccount(props.editingAccount.id, payload)
      emit('saved', 'Đã cập nhật tài khoản ngân hàng thành công.')
    } else {
      await CreatorWithdrawalService.createBankAccount(payload)
      emit('saved', 'Đã thêm tài khoản ngân hàng mới thành công.')
    }
  } catch (err: unknown) {
    fieldErrors.value = getValidationErrors(err)
    formError.value = mapWithdrawalApiError(err, 'Không thể lưu tài khoản ngân hàng.')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      :aria-label="editingAccount ? 'Chỉnh sửa tài khoản ngân hàng' : 'Thêm tài khoản ngân hàng'"
      @click.self="!isSubmitting && emit('close')"
    >
      <div class="modal-card">
        <header class="modal-header">
          <h3 class="modal-title">
            {{ editingAccount ? 'Chỉnh sửa tài khoản ngân hàng' : 'Thêm tài khoản ngân hàng' }}
          </h3>
          <button
            type="button"
            class="btn-close"
            :disabled="isSubmitting"
            aria-label="Đóng"
            @click="emit('close')"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </header>

        <div v-if="isLoadingDetail" class="loading-box">
          Đang tải thông tin tài khoản...
        </div>

        <form v-else class="bank-form" @submit.prevent="handleSubmit">
          <div v-if="editingAccount" class="snapshot-notice">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i> Cập nhật tài khoản hoặc ảnh QR chỉ áp dụng cho các yêu cầu rút tiền mới. Mọi yêu cầu cũ vẫn giữ nguyên snapshot ngân hàng đã lưu.
          </div>

          <div v-if="formError" class="alert-error" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ formError }}
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="bank-name" class="form-label">Tên ngân hàng *</label>
              <input
                id="bank-name"
                v-model="bankName"
                type="text"
                maxlength="100"
                class="form-input"
                placeholder="VD: Vietcombank, MB Bank, Techcombank"
                required
              />
              <span v-if="firstError('bank_name')" class="field-error">{{ firstError('bank_name') }}</span>
            </div>

            <div class="form-group">
              <label for="bank-code" class="form-label">Mã ngân hàng (tùy chọn)</label>
              <input
                id="bank-code"
                v-model="bankCode"
                type="text"
                maxlength="32"
                class="form-input"
                placeholder="VD: VCB, MBB, TCB"
              />
              <span v-if="firstError('bank_code')" class="field-error">{{ firstError('bank_code') }}</span>
            </div>
          </div>

          <div class="form-group">
            <label for="account-holder" class="form-label">Tên chủ tài khoản *</label>
            <input
              id="account-holder"
              v-model="accountHolderName"
              type="text"
              maxlength="150"
              class="form-input"
              placeholder="VD: NGUYEN VAN A"
              required
            />
            <span v-if="firstError('account_holder_name')" class="field-error">
              {{ firstError('account_holder_name') }}
            </span>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="account-number" class="form-label">Số tài khoản *</label>
              <input
                id="account-number"
                v-model="accountNumber"
                type="text"
                maxlength="40"
                autocomplete="off"
                class="form-input mono-input"
                placeholder="6–30 ký tự chữ/số"
                required
              />
              <span v-if="firstError('account_number')" class="field-error">
                {{ firstError('account_number') }}
              </span>
            </div>

            <div class="form-group">
              <label for="bank-branch" class="form-label">Chi nhánh (tùy chọn)</label>
              <input
                id="bank-branch"
                v-model="branch"
                type="text"
                maxlength="150"
                class="form-input"
                placeholder="VD: Hà Nội"
              />
              <span v-if="firstError('branch')" class="field-error">{{ firstError('branch') }}</span>
            </div>
          </div>

          <!-- QR Image Upload -->
          <div class="form-group">
            <label for="qr-file" class="form-label">Ảnh mã QR nhận tiền (tùy chọn — JPG, PNG, WEBP tối đa 2MB)</label>
            <input
              id="qr-file"
              type="file"
              accept="image/jpeg,image/png,image/webp"
              class="file-input"
              @change="handleFileChange"
            />
            <span v-if="qrClientError" class="field-error">{{ qrClientError }}</span>
            <span v-else-if="firstError('qr_image')" class="field-error">{{ firstError('qr_image') }}</span>

            <div v-if="localQrPreviewUrl" class="qr-preview-wrap">
              <img :src="localQrPreviewUrl" alt="Xem trước ảnh QR mới" class="qr-local-img" />
              <button type="button" class="btn-remove-qr" @click="handleRemoveSelectedFile">
                Bỏ ảnh vừa chọn
              </button>
            </div>

            <div v-else-if="existingQrUrl && !removeQr" class="qr-existing-wrap">
              <PrivateQrPreview :qr-url="existingQrUrl" alt="Ảnh QR hiện tại" />
              <button type="button" class="btn-remove-qr" @click="removeQr = true">
                Xóa ảnh QR hiện tại
              </button>
            </div>

            <div v-else-if="removeQr" class="removed-qr-note">
              Ảnh QR sẽ được gỡ bỏ khi bạn lưu thay đổi.
              <button type="button" class="btn-link" @click="removeQr = false">Hoàn tác</button>
            </div>
          </div>

          <label class="checkbox-label">
            <input v-model="isDefault" type="checkbox" />
            <span>Đặt làm tài khoản ngân hàng mặc định (chỉ tối đa 1 tài khoản mặc định)</span>
          </label>

          <footer class="modal-footer">
            <button
              type="button"
              class="btn-secondary"
              :disabled="isSubmitting"
              @click="emit('close')"
            >
              Hủy
            </button>
            <button type="submit" class="btn-primary" :disabled="isSubmitting">
              {{ isSubmitting ? 'Đang lưu...' : editingAccount ? 'Lưu thay đổi' : 'Thêm tài khoản' }}
            </button>
          </footer>
        </form>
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
  max-width: 580px;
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

.modal-title {
  margin: 0;
  font-size: var(--font-size-lg);
  color: var(--color-text-primary);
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

.loading-box {
  padding: var(--spacing-xl);
  text-align: center;
  color: var(--color-text-secondary);
}

.bank-form {
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.snapshot-notice {
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background-color: var(--color-primary-soft);
  border: 1px solid rgba(56, 189, 248, 0.3);
  color: var(--color-primary);
  font-size: var(--font-size-xs);
  line-height: 1.5;
}

.alert-error {
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
  font-size: var(--font-size-sm);
}

.form-row-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-sm);
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.form-label {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-secondary);
}

.form-input,
.file-input {
  width: 100%;
  padding: 10px 12px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-surface);
  color: var(--color-text-primary);
  font-size: var(--font-size-sm);
}

.form-input:focus {
  outline: none;
  border-color: var(--color-primary);
}

.mono-input {
  font-family: var(--font-family-mono);
}

.field-error {
  font-size: var(--font-size-xs);
  color: var(--color-danger);
}

.qr-preview-wrap,
.qr-existing-wrap {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;
  margin-top: 6px;
}

.qr-local-img {
  max-width: 180px;
  max-height: 180px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border-subtle);
}

.btn-remove-qr {
  padding: 5px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid rgba(239, 68, 68, 0.35);
  background-color: var(--color-danger-soft);
  color: var(--color-danger);
  font-size: var(--font-size-xs);
  cursor: pointer;
}

.removed-qr-note {
  font-size: var(--font-size-xs);
  color: var(--color-warning);
}

.btn-link {
  background: none;
  border: none;
  color: var(--color-primary);
  cursor: pointer;
  text-decoration: underline;
  font-size: var(--font-size-xs);
}

.checkbox-label {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: var(--font-size-sm);
  color: var(--color-text-primary);
  cursor: pointer;
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: var(--spacing-sm);
  padding-top: var(--spacing-sm);
  border-top: 1px solid var(--color-border);
}

.btn-secondary {
  padding: 10px 16px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: var(--font-size-sm);
  cursor: pointer;
}

.btn-primary {
  padding: 10px 18px;
  border-radius: var(--radius-md);
  border: none;
  background-color: var(--color-primary);
  color: var(--color-text-inverse);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
}

.btn-primary:hover:not(:disabled) {
  background-color: var(--color-primary-hover);
}

.btn-primary:disabled,
.btn-secondary:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

@media (max-width: 600px) {
  .form-row-2 {
    grid-template-columns: 1fr;
  }
}
</style>
