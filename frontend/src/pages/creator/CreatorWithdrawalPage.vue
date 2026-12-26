<script setup lang="ts">
import { ref, toRef, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import CreatorLayout from '@/layouts/CreatorLayout.vue'
import WithdrawalBalanceCards from '@/components/creator/withdrawal/WithdrawalBalanceCards.vue'
import WithdrawalEligibilityCard from '@/components/creator/withdrawal/WithdrawalEligibilityCard.vue'
import BankAccountList from '@/components/creator/withdrawal/BankAccountList.vue'
import BankAccountFormModal from '@/components/creator/withdrawal/BankAccountFormModal.vue'
import CreateWithdrawalModal from '@/components/creator/withdrawal/CreateWithdrawalModal.vue'
import WithdrawalHistoryTable from '@/components/creator/withdrawal/WithdrawalHistoryTable.vue'
import WithdrawalDetailModal from '@/components/creator/withdrawal/WithdrawalDetailModal.vue'
import { CreatorWithdrawalService } from '@/services/creatorWithdrawalService'
import { useAuthStore } from '@/stores/auth'
import { useWalletStore } from '@/stores/wallet'
import { useWithdrawalRealtime } from '@/composables/useWithdrawalRealtime'
import { mapWithdrawalApiError } from '@/utils/withdrawal'
import type {
  CreatorBankAccountSummary,
  CreatorWithdrawalBalance,
  CreatorWithdrawalDetail,
  CreatorWithdrawalSummary,
  WithdrawalPaginationMeta,
  WithdrawalStatus,
} from '@/types/withdrawal'
import type { WithdrawalEventName, WithdrawalRealtimePayload } from '@/types/notification'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const walletStore = useWalletStore()

// Balance & Eligibility State
const balance = ref<CreatorWithdrawalBalance | null>(null)
const isBalanceLoading = ref(false)
const balanceError = ref<string | null>(null)

// Bank Accounts State
const bankAccounts = ref<CreatorBankAccountSummary[]>([])
const isBanksLoading = ref(false)
const banksError = ref<string | null>(null)
const busyBankId = ref<number | null>(null)

// History State
const withdrawals = ref<CreatorWithdrawalSummary[]>([])
const historyMeta = ref<WithdrawalPaginationMeta | null>(null)
const statusFilter = ref<WithdrawalStatus | 'all'>('all')
const currentPage = ref(1)
const isHistoryLoading = ref(false)
const historyError = ref<string | null>(null)

// Toast / Feedback banner
const feedbackMessage = ref<string | null>(null)
const feedbackType = ref<'success' | 'error'>('success')
let feedbackTimer: ReturnType<typeof setTimeout> | null = null

// Modals State
const isBankModalOpen = ref(false)
const editingBank = ref<CreatorBankAccountSummary | null>(null)
const isCreateModalOpen = ref(false)
const selectedDetailId = ref<number | null>(null)
const isDetailModalOpen = ref(false)
const detailRefreshKey = ref(0)

function showFeedback(message: string, type: 'success' | 'error' = 'success') {
  feedbackMessage.value = message
  feedbackType.value = type
  if (feedbackTimer) clearTimeout(feedbackTimer)
  feedbackTimer = setTimeout(() => {
    feedbackMessage.value = null
  }, 5000)
}

async function loadBalance() {
  // Keep the Coin balance in the page header in step with this page
  walletStore.fetchWallet(true)
  isBalanceLoading.value = true
  balanceError.value = null
  try {
    balance.value = await CreatorWithdrawalService.getBalance()
  } catch (err: unknown) {
    balanceError.value = mapWithdrawalApiError(err, 'Không thể tải thông tin số dư rút tiền.')
  } finally {
    isBalanceLoading.value = false
  }
}

async function loadBankAccounts() {
  isBanksLoading.value = true
  banksError.value = null
  try {
    bankAccounts.value = await CreatorWithdrawalService.listBankAccounts()
  } catch (err: unknown) {
    banksError.value = mapWithdrawalApiError(err, 'Không thể tải danh sách tài khoản ngân hàng.')
  } finally {
    isBanksLoading.value = false
  }
}

async function loadHistory(page = currentPage.value) {
  isHistoryLoading.value = true
  historyError.value = null
  currentPage.value = page
  try {
    const res = await CreatorWithdrawalService.listWithdrawals({
      status: statusFilter.value,
      page,
      per_page: 10,
    })
    withdrawals.value = res.data || []
    historyMeta.value = res.meta || null
  } catch (err: unknown) {
    historyError.value = mapWithdrawalApiError(err, 'Không thể tải lịch sử yêu cầu rút tiền.')
  } finally {
    isHistoryLoading.value = false
  }
}

async function refreshAll() {
  await Promise.all([loadBalance(), loadBankAccounts(), loadHistory(currentPage.value)])
}

// Bank Account Handlers
function openAddBankModal() {
  editingBank.value = null
  isBankModalOpen.value = true
}

function openEditBankModal(account: CreatorBankAccountSummary) {
  editingBank.value = account
  isBankModalOpen.value = true
}

async function handleBankSaved(message: string) {
  isBankModalOpen.value = false
  editingBank.value = null
  showFeedback(message, 'success')
  await Promise.all([loadBankAccounts(), loadBalance()])
}

async function handleSetDefaultBank(account: CreatorBankAccountSummary) {
  if (busyBankId.value !== null) return
  busyBankId.value = account.id
  try {
    await CreatorWithdrawalService.setDefaultBankAccount(account.id)
    showFeedback(`Đã đặt ${account.bank_name} (${account.account_number_masked}) làm mặc định.`, 'success')
    await Promise.all([loadBankAccounts(), loadBalance()])
  } catch (err: unknown) {
    showFeedback(mapWithdrawalApiError(err, 'Không thể đặt tài khoản mặc định.'), 'error')
  } finally {
    busyBankId.value = null
  }
}

async function handleDeleteBank(account: CreatorBankAccountSummary) {
  if (busyBankId.value !== null) return
  busyBankId.value = account.id
  try {
    await CreatorWithdrawalService.deleteBankAccount(account.id)
    showFeedback('Đã xóa tài khoản ngân hàng.', 'success')
    await Promise.all([loadBankAccounts(), loadBalance()])
  } catch (err: unknown) {
    showFeedback(mapWithdrawalApiError(err, 'Không thể xóa tài khoản ngân hàng.'), 'error')
  } finally {
    busyBankId.value = null
  }
}

// Create Withdrawal Handler
async function handleWithdrawalCreated(detail: CreatorWithdrawalDetail) {
  showFeedback(`Đã gửi yêu cầu rút tiền ${detail.withdrawal_code} thành công.`, 'success')
  statusFilter.value = 'all'
  await Promise.all([loadBalance(), loadHistory(1)])
}

// History & Detail Handlers
function handleStatusChange(status: WithdrawalStatus | 'all') {
  statusFilter.value = status
  loadHistory(1)
}

function openDetailModal(item: CreatorWithdrawalSummary) {
  selectedDetailId.value = item.id
  isDetailModalOpen.value = true
}

function closeDetailModal() {
  isDetailModalOpen.value = false
  selectedDetailId.value = null
  if (route.params.id) {
    router.replace({ name: 'creator-withdrawals' })
  }
}

async function handleWithdrawalCancelled(detail: CreatorWithdrawalDetail) {
  showFeedback(`Đã hủy yêu cầu ${detail.withdrawal_code} và hoàn lại Coin vào ví.`, 'success')
  await Promise.all([loadBalance(), loadHistory(currentPage.value)])
}

async function handleWithdrawalStatusRefreshed() {
  await Promise.all([loadBalance(), loadHistory(currentPage.value)])
}

// Deep link `/creator/withdrawals/:id`
watch(
  () => route.params.id,
  (rawId) => {
    if (!rawId) return
    const parsed = Number(rawId)
    if (Number.isInteger(parsed) && parsed > 0) {
      selectedDetailId.value = parsed
      isDetailModalOpen.value = true
    }
  },
  { immediate: true }
)

// Realtime Integration (P5.1) — never mutates balances locally; always refreshes from API
function handleRealtimeWithdrawalEvent(
  eventName: WithdrawalEventName,
  payload: WithdrawalRealtimePayload
) {
  const balanceImpactingEvents: WithdrawalEventName[] = [
    'withdrawal.created',
    'withdrawal.cancelled',
    'withdrawal.rejected',
    'withdrawal.paid',
    'withdrawal.failed',
    'withdrawal.processing',
  ]
  if (balanceImpactingEvents.includes(eventName)) {
    loadBalance()
  }
  loadHistory(currentPage.value)
  if (isDetailModalOpen.value && selectedDetailId.value === payload.withdrawal_id) {
    detailRefreshKey.value++
  }
}

useWithdrawalRealtime(toRef(authStore, 'user'), {
  onCreatorEvent: handleRealtimeWithdrawalEvent,
  onReconnect: () => {
    refreshAll()
    if (isDetailModalOpen.value && selectedDetailId.value) {
      detailRefreshKey.value++
    }
  },
})

onMounted(() => {
  refreshAll()
})
</script>

<template>
  <CreatorLayout>
    <div class="creator-withdrawal-page">
      <!-- Page Header -->
      <header class="page-header">
        <div>
          <h1 class="page-title">Rút tiền tác giả</h1>
          <p class="page-subtitle">
            Quản lý số dư đủ điều kiện rút, tài khoản ngân hàng nhận tiền và theo dõi lịch sử chi trả doanh thu sáng tác.
          </p>
        </div>
        <button
          type="button"
          class="btn-refresh"
          :disabled="isBalanceLoading || isHistoryLoading"
          @click="refreshAll"
        >
          <span :class="{ spinning: isBalanceLoading || isHistoryLoading }"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i></span>
          <span>Làm mới</span>
        </button>
      </header>

      <!-- Feedback Toast Banner -->
      <div
        v-if="feedbackMessage"
        class="feedback-banner"
        :class="feedbackType === 'error' ? 'banner-error' : 'banner-success'"
        role="status"
      >
        <span><i :class="feedbackType === 'error' ? 'fa-solid fa-triangle-exclamation' : 'fa-solid fa-check'" aria-hidden="true"></i> {{ feedbackMessage }}</span>
        <button type="button" class="btn-dismiss" @click="feedbackMessage = null"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>

      <!-- 1. Wallet Summary -->
      <WithdrawalBalanceCards
        :balance="balance"
        :is-loading="isBalanceLoading"
        :error="balanceError"
        @retry="loadBalance"
      />

      <!-- 2. Eligibility & Primary CTA -->
      <WithdrawalEligibilityCard
        :balance="balance"
        :bank-accounts-count="bankAccounts.length"
        :is-loading="isBalanceLoading || isBanksLoading"
        :error="balanceError"
        @open-create="isCreateModalOpen = true"
        @open-add-bank="openAddBankModal"
        @retry="loadBalance"
      />

      <!-- 3. Bank Account Management -->
      <BankAccountList
        :accounts="bankAccounts"
        :is-loading="isBanksLoading"
        :error="banksError"
        :busy-account-id="busyBankId"
        @retry="loadBankAccounts"
        @add="openAddBankModal"
        @edit="openEditBankModal"
        @set-default="handleSetDefaultBank"
        @delete="handleDeleteBank"
      />

      <!-- 4. Withdrawal History -->
      <WithdrawalHistoryTable
        :items="withdrawals"
        :meta="historyMeta"
        :active-status="statusFilter"
        :is-loading="isHistoryLoading"
        :error="historyError"
        @change-status="handleStatusChange"
        @change-page="loadHistory"
        @select-item="openDetailModal"
        @retry="loadHistory(currentPage)"
      />

      <!-- Modals -->
      <BankAccountFormModal
        :is-open="isBankModalOpen"
        :editing-account="editingBank"
        @close="isBankModalOpen = false"
        @saved="handleBankSaved"
      />

      <CreateWithdrawalModal
        :is-open="isCreateModalOpen"
        :balance="balance"
        :bank-accounts="bankAccounts"
        @close="isCreateModalOpen = false"
        @created="handleWithdrawalCreated"
      />

      <WithdrawalDetailModal
        :is-open="isDetailModalOpen"
        :withdrawal-id="selectedDetailId"
        :refresh-key="detailRefreshKey"
        @close="closeDetailModal"
        @cancelled="handleWithdrawalCancelled"
        @status-refreshed="handleWithdrawalStatusRefreshed"
      />
    </div>
  </CreatorLayout>
</template>

<style scoped>
.creator-withdrawal-page {
  max-width: var(--container-max-width);
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-lg);
}

.page-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-md);
  flex-wrap: wrap;
}

.page-title {
  margin: 0 0 6px;
  font-size: var(--font-size-2xl);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
}

.page-subtitle {
  margin: 0;
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
}

.btn-refresh {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 9px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-medium);
  cursor: pointer;
}

.btn-refresh:hover:not(:disabled) {
  border-color: var(--color-primary);
  color: var(--color-primary);
}

.btn-refresh:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.spinning {
  display: inline-block;
  animation: spin 1s linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

.feedback-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  padding: 12px 16px;
  border-radius: var(--radius-md);
  font-size: var(--font-size-sm);
  border: 1px solid transparent;
}

.banner-success {
  background-color: var(--color-success-soft);
  border-color: rgba(16, 185, 129, 0.35);
  color: var(--color-success);
}

.banner-error {
  background-color: var(--color-danger-soft);
  border-color: rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
}

.btn-dismiss,
.btn-retry {
  background: transparent;
  border: 1px solid currentColor;
  border-radius: var(--radius-sm);
  color: inherit;
  padding: 4px 10px;
  font-size: var(--font-size-xs);
  cursor: pointer;
}
</style>
