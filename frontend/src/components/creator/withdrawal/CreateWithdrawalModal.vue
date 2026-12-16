<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { CreatorWithdrawalService } from '@/services/creatorWithdrawalService'
import { getValidationErrors } from '@/services/httpClient'
import {
  formatCoin,
  formatVnd,
  generateIdempotencyKey,
  mapWithdrawalApiError,
} from '@/utils/withdrawal'
import WithdrawalStatusBadge from './WithdrawalStatusBadge.vue'
import type {
  CreatorBankAccountSummary,
  CreatorWithdrawalBalance,
  CreatorWithdrawalDetail,
} from '@/types/withdrawal'

const props = defineProps<{
  isOpen: boolean
  balance: CreatorWithdrawalBalance | null
  bankAccounts: CreatorBankAccountSummary[]
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'created', detail: CreatorWithdrawalDetail): void
}>()

type ModalStep = 'form' | 'confirm' | 'success'
const step = ref<ModalStep>('form')

const amountMode = ref<'quick' | 'custom' | 'all'>('quick')
const selectedAmountVnd = ref<number>(50000)
const customAmountInput = ref<string>('')
const selectedBankAccountId = ref<number | null>(null)
const note = ref<string>('')

// Idempotency key state: preserved across retries of the same submission, regenerated when user modifies input or starts a new withdrawal
const currentIdempotencyKey = ref<string>(generateIdempotencyKey('cw'))
const lockedPayloadSignature = ref<string | null>(null)

const isSubmitting = ref(false)
const apiError = ref<string | null>(null)
const fieldErrors = ref<Record<string, string[]>>({})
const createdWithdrawal = ref<CreatorWithdrawalDetail | null>(null)

const minVnd = computed(() => props.balance?.min_withdrawal_vnd ?? 50000)
const exchangeRate = computed(() => Math.max(1, props.balance?.exchange_rate ?? 1000))
const feeVnd = computed(() => props.balance?.fee_vnd ?? 0)
const eligibleVnd = computed(() => props.balance?.eligible_vnd ?? 0)
const quickAmounts = computed(() => props.balance?.quick_amounts_vnd ?? [50000, 100000, 200000, 500000])

const effectiveAmountVnd = computed(() => {
  if (amountMode.value === 'all') {
    return eligibleVnd.value
  }
  if (amountMode.value === 'custom') {
    const parsed = parseInt(String(customAmountInput.value).replace(/[^\d]/g, ''), 10)
    return Number.isFinite(parsed) ? parsed : 0
  }
  return selectedAmountVnd.value
})

// Display preview only; backend is the single source of truth for Coin deduction
const previewCoins = computed(() => Math.floor(effectiveAmountVnd.value / exchangeRate.value))
const previewNetVnd = computed(() => Math.max(0, effectiveAmountVnd.value - feeVnd.value))

const selectedBank = computed(
  () => props.bankAccounts.find((b) => b.id === selectedBankAccountId.value) || null
)

const clientValidationError = computed(() => {
  if (!props.balance?.can_withdraw) {
    return props.balance?.block_reason || 'Tài khoản hiện chưa đủ điều kiện rút tiền.'
  }
  if (!selectedBankAccountId.value) {
    return 'Vui lòng chọn tài khoản ngân hàng nhận tiền.'
  }
  if (effectiveAmountVnd.value < minVnd.value) {
    return `Số tiền rút tối thiểu là ${formatVnd(minVnd.value)}.`
  }
  if (effectiveAmountVnd.value > eligibleVnd.value) {
    return `Số tiền yêu cầu vượt quá số dư có thể rút (${formatVnd(eligibleVnd.value)}).`
  }
  if (effectiveAmountVnd.value % exchangeRate.value !== 0) {
    return `Số tiền rút phải là bội số của ${formatVnd(exchangeRate.value)}.`
  }
  return null
})

function buildPayloadSignature(): string {
  return JSON.stringify({
    amount_vnd: effectiveAmountVnd.value,
    bank_account_id: selectedBankAccountId.value,
    note: note.value.trim(),
  })
}

function initializeModal() {
  step.value = 'form'
  apiError.value = null
  fieldErrors.value = {}
  createdWithdrawal.value = null
  note.value = ''
  customAmountInput.value = ''

  const defaultBank = props.bankAccounts.find((b) => b.is_default) || props.bankAccounts[0] || null
  selectedBankAccountId.value = defaultBank ? defaultBank.id : null

  const firstValidQuick = quickAmounts.value.find((amt) => amt >= minVnd.value && amt <= eligibleVnd.value)
  if (firstValidQuick) {
    amountMode.value = 'quick'
    selectedAmountVnd.value = firstValidQuick
  } else {
    amountMode.value = 'all'
    selectedAmountVnd.value = eligibleVnd.value
  }

  // Fresh idempotency key for every new modal session
  currentIdempotencyKey.value = generateIdempotencyKey('cw')
  lockedPayloadSignature.value = null
}

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      initializeModal()
    }
  },
  { immediate: true }
)

function selectQuickAmount(amount: number) {
  amountMode.value = 'quick'
  selectedAmountVnd.value = amount
  apiError.value = null
}

function selectAllEligible() {
  amountMode.value = 'all'
  selectedAmountVnd.value = eligibleVnd.value
  apiError.value = null
}

function selectCustomMode() {
  amountMode.value = 'custom'
  if (!customAmountInput.value) {
    customAmountInput.value = String(Math.min(Math.max(minVnd.value, 50000), eligibleVnd.value || minVnd.value))
  }
  apiError.value = null
}

function proceedToConfirm() {
  apiError.value = null
  fieldErrors.value = {}
  if (clientValidationError.value) {
    apiError.value = clientValidationError.value
    return
  }

  const sig = buildPayloadSignature()
  if (lockedPayloadSignature.value !== null && lockedPayloadSignature.value !== sig) {
    // Payload changed deliberately by user -> issue a fresh idempotency key
    currentIdempotencyKey.value = generateIdempotencyKey('cw')
  }
  lockedPayloadSignature.value = sig
  step.value = 'confirm'
}

async function submitWithdrawal() {
  if (isSubmitting.value || !selectedBankAccountId.value) return
  isSubmitting.value = true
  apiError.value = null
  fieldErrors.value = {}

  try {
    // Strictly send ONLY whitelisted fields accepted by StoreCreatorWithdrawalRequest
    const detail = await CreatorWithdrawalService.createWithdrawal(
      {
        amount_vnd: effectiveAmountVnd.value,
        bank_account_id: selectedBankAccountId.value,
        note: note.value.trim() || null,
      },
      currentIdempotencyKey.value
    )
    createdWithdrawal.value = detail
    step.value = 'success'
    emit('created', detail)
  } catch (err: unknown) {
    fieldErrors.value = getValidationErrors(err)
    apiError.value = mapWithdrawalApiError(
      err,
      'Không thể gửi yêu cầu rút tiền. Vui lòng kiểm tra lại và thử lại.'
    )
    // Preserve currentIdempotencyKey when retrying the exact same payload after timeout/network/5xx
  } finally {
    isSubmitting.value = false
  }
}

function startAnotherRequest() {
  initializeModal()
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-label="Tạo yêu cầu rút tiền"
      @click.self="!isSubmitting && emit('close')"
    >
      <div class="modal-card">
        <header class="modal-header">
          <h3 class="modal-title">
            <template v-if="step === 'form'">Tạo yêu cầu rút tiền</template>
            <template v-else-if="step === 'confirm'">Xác nhận yêu cầu rút tiền</template>
            <template v-else>Đã tiếp nhận yêu cầu rút tiền</template>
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

        <!-- STEP 1: FORM -->
        <div v-if="step === 'form'" class="modal-body">
          <div class="summary-strip">
            <span>Số dư có thể rút hiện tại:</span>
            <strong class="coin-gold">
              {{ formatCoin(balance?.eligible_coins) }} Coin ({{ formatVnd(eligibleVnd) }})
            </strong>
          </div>

          <div v-if="apiError" class="alert-error" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ apiError }}
          </div>
          <div v-else-if="clientValidationError" class="alert-error" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ clientValidationError }}
          </div>

          <!-- Quick amounts -->
          <div class="form-group">
            <label class="form-label">Chọn số tiền muốn rút</label>
            <div class="quick-grid">
              <button
                v-for="amt in quickAmounts"
                :key="amt"
                type="button"
                class="quick-chip"
                :class="{ active: amountMode === 'quick' && selectedAmountVnd === amt }"
                :disabled="amt > eligibleVnd"
                @click="selectQuickAmount(amt)"
              >
                {{ formatVnd(amt) }}
              </button>
              <button
                type="button"
                class="quick-chip"
                :class="{ active: amountMode === 'all' }"
                :disabled="eligibleVnd < minVnd"
                @click="selectAllEligible"
              >
                Rút toàn bộ
              </button>
              <button
                type="button"
                class="quick-chip"
                :class="{ active: amountMode === 'custom' }"
                @click="selectCustomMode"
              >
                Tùy chỉnh
              </button>
            </div>
          </div>

          <!-- Custom amount input -->
          <div v-if="amountMode === 'custom'" class="form-group">
            <label for="custom-vnd" class="form-label">
              Nhập số tiền (VNĐ — tối thiểu {{ formatVnd(minVnd) }}, bội số {{ formatVnd(exchangeRate) }})
            </label>
            <input
              id="custom-vnd"
              v-model="customAmountInput"
              type="number"
              :min="minVnd"
              :max="eligibleVnd"
              :step="exchangeRate"
              class="form-input mono-input"
              placeholder="VD: 150000"
            />
            <span v-if="fieldErrors.amount_vnd?.[0]" class="field-error">
              {{ fieldErrors.amount_vnd[0] }}
            </span>
          </div>

          <!-- Bank account selector -->
          <div class="form-group">
            <label for="bank-select" class="form-label">Tài khoản ngân hàng nhận tiền *</label>
            <select id="bank-select" v-model="selectedBankAccountId" class="form-input">
              <option :value="null" disabled>-- Chọn tài khoản ngân hàng --</option>
              <option v-for="acc in bankAccounts" :key="acc.id" :value="acc.id">
                {{ acc.bank_name }} · {{ acc.account_number_masked }} ({{ acc.account_holder_name }}){{ acc.is_default ? ' [Mặc định]' : '' }}
              </option>
            </select>
            <span v-if="fieldErrors.bank_account_id?.[0]" class="field-error">
              {{ fieldErrors.bank_account_id[0] }}
            </span>
          </div>

          <!-- Optional Note -->
          <div class="form-group">
            <label for="withdrawal-note" class="form-label">Ghi chú cho quản trị viên (tùy chọn)</label>
            <textarea
              id="withdrawal-note"
              v-model="note"
              rows="2"
              maxlength="500"
              class="form-input"
              placeholder="Ghi chú thêm nếu cần (tối đa 500 ký tự)"
            ></textarea>
            <span v-if="fieldErrors.note?.[0]" class="field-error">{{ fieldErrors.note[0] }}</span>
          </div>

          <!-- Live Breakdown Preview -->
          <div class="breakdown-box">
            <div class="breakdown-row">
              <span>Số tiền yêu cầu</span>
              <strong>{{ formatVnd(effectiveAmountVnd) }}</strong>
            </div>
            <div class="breakdown-row">
              <span>Quy đổi dự kiến (1 Coin = {{ formatVnd(exchangeRate) }})</span>
              <strong class="coin-gold">{{ formatCoin(previewCoins) }} Coin</strong>
            </div>
            <div class="breakdown-row">
              <span>Phí rút tiền</span>
              <span>{{ formatVnd(feeVnd) }}</span>
            </div>
            <div class="breakdown-row breakdown-total">
              <span>Số tiền dự kiến nhận</span>
              <strong class="text-success">{{ formatVnd(previewNetVnd) }}</strong>
            </div>
          </div>

          <footer class="modal-footer">
            <button type="button" class="btn-secondary" @click="emit('close')">Đóng</button>
            <button
              type="button"
              class="btn-primary"
              :disabled="Boolean(clientValidationError)"
              @click="proceedToConfirm"
            >
              Tiếp tục xác nhận <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
          </footer>
        </div>

        <!-- STEP 2: CONFIRMATION -->
        <div v-else-if="step === 'confirm'" class="modal-body">
          <p class="confirm-intro">
            Vui lòng kiểm tra kỹ số tiền và thông tin ngân hàng trước khi xác nhận. Số Coin tương ứng sẽ được hệ thống giữ chỗ an toàn ngay sau khi gửi.
          </p>

          <div v-if="apiError" class="alert-error" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ apiError }}
          </div>

          <div class="confirm-summary-card">
            <div class="breakdown-row">
              <span>Số tiền rút</span>
              <strong class="text-primary">{{ formatVnd(effectiveAmountVnd) }}</strong>
            </div>
            <div class="breakdown-row">
              <span>Số Coin giữ chỗ dự kiến</span>
              <strong class="coin-gold">{{ formatCoin(previewCoins) }} Coin</strong>
            </div>
            <div class="breakdown-row">
              <span>Phí rút tiền</span>
              <span>{{ formatVnd(feeVnd) }}</span>
            </div>
            <div class="breakdown-row">
              <span>Dự kiến thực nhận</span>
              <strong class="text-success">{{ formatVnd(previewNetVnd) }}</strong>
            </div>
            <hr class="divider" />
            <div class="breakdown-row">
              <span>Ngân hàng</span>
              <strong>{{ selectedBank?.bank_name }}</strong>
            </div>
            <div class="breakdown-row">
              <span>Chủ tài khoản</span>
              <strong>{{ selectedBank?.account_holder_name }}</strong>
            </div>
            <div class="breakdown-row">
              <span>Số tài khoản</span>
              <code class="masked-code">{{ selectedBank?.account_number_masked }}</code>
            </div>
            <div v-if="note.trim()" class="breakdown-row">
              <span>Ghi chú</span>
              <span>{{ note.trim() }}</span>
            </div>
          </div>

          <footer class="modal-footer">
            <button
              type="button"
              class="btn-secondary"
              :disabled="isSubmitting"
              @click="step = 'form'"
            >
              <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Quay lại chỉnh sửa
            </button>
            <button
              type="button"
              class="btn-primary"
              :disabled="isSubmitting"
              @click="submitWithdrawal"
            >
              {{ isSubmitting ? 'Đang gửi yêu cầu...' : apiError ? 'Thử gửi lại' : 'Xác nhận gửi yêu cầu' }}
            </button>
          </footer>
        </div>

        <!-- STEP 3: SUCCESS -->
        <div v-else-if="step === 'success' && createdWithdrawal" class="modal-body success-body">
          <div class="success-icon" aria-hidden="true"><i class="fa-solid fa-check" aria-hidden="true"></i></div>
          <h4 class="success-title">Gửi yêu cầu rút tiền thành công!</h4>
          <p class="success-desc">
            Yêu cầu của bạn đã được tạo và số Coin tương ứng đã được giữ chỗ an toàn. Quản trị viên sẽ tiếp nhận và xử lý chuyển khoản.
          </p>

          <div class="confirm-summary-card">
            <div class="breakdown-row">
              <span>Mã yêu cầu</span>
              <code class="masked-code">{{ createdWithdrawal.withdrawal_code }}</code>
            </div>
            <div class="breakdown-row">
              <span>Trạng thái</span>
              <WithdrawalStatusBadge :status="createdWithdrawal.status" />
            </div>
            <div class="breakdown-row">
              <span>Số tiền</span>
              <strong class="text-success">{{ formatVnd(createdWithdrawal.net_amount_vnd) }}</strong>
            </div>
            <div class="breakdown-row">
              <span>Số Coin đã giữ chỗ</span>
              <strong class="coin-gold">{{ formatCoin(createdWithdrawal.amount_coin) }} Coin</strong>
            </div>
            <div class="breakdown-row">
              <span>Tài khoản nhận</span>
              <span>{{ createdWithdrawal.bank_name }} · {{ createdWithdrawal.account_number_masked }}</span>
            </div>
          </div>

          <footer class="modal-footer">
            <button
              v-if="balance?.can_withdraw"
              type="button"
              class="btn-secondary"
              @click="startAnotherRequest"
            >
              Tạo yêu cầu khác
            </button>
            <button type="button" class="btn-primary" @click="emit('close')">Hoàn tất</button>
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
  max-width: 560px;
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

.modal-body {
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.summary-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 10px 14px;
  border-radius: var(--radius-md);
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
  flex-wrap: wrap;
}

.alert-error {
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
  font-size: var(--font-size-sm);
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

.quick-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
}

.quick-chip {
  padding: 10px 8px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-surface);
  color: var(--color-text-primary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.quick-chip:hover:not(:disabled) {
  border-color: var(--color-primary);
}

.quick-chip.active {
  background-color: var(--color-primary-soft);
  border-color: var(--color-primary);
  color: var(--color-primary);
}

.quick-chip:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.form-input {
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

.breakdown-box,
.confirm-summary-card {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.breakdown-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
}

.breakdown-row strong {
  color: var(--color-text-primary);
}

.breakdown-total {
  padding-top: 8px;
  border-top: 1px solid var(--color-border);
  font-weight: var(--font-weight-semibold);
}

.divider {
  border: none;
  border-top: 1px solid var(--color-border);
  margin: 4px 0;
}

.coin-gold {
  color: var(--color-warning) !important;
}

.text-primary {
  color: var(--color-primary) !important;
}

.text-success {
  color: var(--color-success) !important;
}

.masked-code {
  font-family: var(--font-family-mono);
  background-color: var(--color-bg-elevated);
  color: var(--color-primary);
  padding: 2px 8px;
  border-radius: var(--radius-xs);
  font-size: var(--font-size-xs);
}

.confirm-intro {
  margin: 0;
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
  line-height: 1.5;
}

.success-body {
  align-items: stretch;
}

.success-icon {
  width: 48px;
  height: 48px;
  margin: 0 auto;
  border-radius: 50%;
  background-color: var(--color-success-soft);
  color: var(--color-success);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 24px;
  font-weight: var(--font-weight-bold);
}

.success-title {
  margin: 0;
  text-align: center;
  font-size: var(--font-size-lg);
  color: var(--color-text-primary);
}

.success-desc {
  margin: 0;
  text-align: center;
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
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
  opacity: 0.45;
  cursor: not-allowed;
}

@media (max-width: 520px) {
  .quick-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
