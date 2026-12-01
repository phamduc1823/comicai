import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { WalletService } from '@/services/walletService'
import { getErrorMessage } from '@/services/httpClient'
import type {
  WalletData,
  CoinTransaction,
  TransactionsResponseData,
  TransactionType,
  TopUpPackage,
} from '@/types/wallet'
import { useAuthStore } from './auth'

export const useWalletStore = defineStore('wallet', () => {
  const authStore = useAuthStore()

  // State
  const wallet = ref<WalletData | null>(null)
  const isLoading = ref(false)
  const walletError = ref<string | null>(null)

  // Transactions State
  const transactions = ref<CoinTransaction[]>([])
  const pagination = ref<Omit<TransactionsResponseData, 'data'> | null>(null)
  const isLoadingTransactions = ref(false)
  const transactionsError = ref<string | null>(null)

  // Getters
  const balance = computed<number>(() => wallet.value?.balance ?? 0)
  const formattedBalance = computed<string>(() => balance.value.toLocaleString('vi-VN'))
  const packages = computed<TopUpPackage[]>(() => wallet.value?.packages ?? [])
  const exchangeRate = computed<number>(() => wallet.value?.exchange_rate ?? 1000)
  const paymentNotice = computed<string>(() => wallet.value?.payment_notice ?? 'Chuyển khoản chính xác số tiền và nội dung chuyển khoản hiển thị trên màn hình.')

  /**
   * Fetch wallet data for current user.
   */
  async function fetchWallet(force = false): Promise<WalletData | null> {
    if (!authStore.isAuthenticated) {
      wallet.value = null
      return null
    }

    if (!force && wallet.value && !walletError.value) {
      return wallet.value
    }

    isLoading.value = true
    walletError.value = null

    try {
      const res = await WalletService.getWallet()
      wallet.value = res.data
      return res.data
    } catch (err: unknown) {
      walletError.value = getErrorMessage(err, 'Không thể tải thông tin ví Coin.')
      return null
    } finally {
      isLoading.value = false
    }
  }

  /**
   * Fetch transaction ledger with optional pagination and filtering.
   */
  async function fetchTransactions(
    page = 1,
    limit = 15,
    type?: TransactionType | string
  ): Promise<TransactionsResponseData | null> {
    if (!authStore.isAuthenticated) {
      transactions.value = []
      pagination.value = null
      return null
    }

    isLoadingTransactions.value = true
    transactionsError.value = null

    try {
      const res = await WalletService.getTransactions(page, limit, type)
      transactions.value = res.data.data
      pagination.value = {
        current_page: res.data.current_page,
        last_page: res.data.last_page,
        per_page: res.data.per_page,
        total: res.data.total,
      }
      return res.data
    } catch (err: unknown) {
      transactionsError.value = getErrorMessage(err, 'Không thể tải lịch sử giao dịch.')
      return null
    } finally {
      isLoadingTransactions.value = false
    }
  }

  /**
   * Directly update balance after a successful unlock or operation.
   */
  function updateBalance(newBalance: number) {
    if (wallet.value) {
      wallet.value.balance = newBalance
    }
  }

  /**
   * Deduct coins locally after an operation.
   */
  function deductCoins(amount: number) {
    if (wallet.value) {
      wallet.value.balance = Math.max(0, wallet.value.balance - amount)
    }
  }

  /**
   * Reset store upon logout.
   */
  function reset() {
    wallet.value = null
    transactions.value = []
    pagination.value = null
    walletError.value = null
    transactionsError.value = null
    isLoading.value = false
    isLoadingTransactions.value = false
  }

  return {
    wallet,
    isLoading,
    walletError,
    transactions,
    pagination,
    isLoadingTransactions,
    transactionsError,
    balance,
    formattedBalance,
    packages,
    exchangeRate,
    paymentNotice,
    fetchWallet,
    fetchTransactions,
    updateBalance,
    deductCoins,
    reset,
  }
})
