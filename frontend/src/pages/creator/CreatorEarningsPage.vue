<script setup lang="ts">
import { ref, computed, onMounted, watch } from 'vue'
import { RouterLink } from 'vue-router'
import CreatorLayout from '@/layouts/CreatorLayout.vue'
import { CreatorEarningsService } from '@/services/creatorEarningsService'
import { getErrorMessage } from '@/services/httpClient'
import type {
  CreatorEarningsSummary,
  CreatorTransactionItem,
  CreatorDebtItem,
  CreatorSaleItem,
  EarningsPaginatedMeta,
} from '@/types/creatorEarnings'

// Date Filter Presets
type DatePreset = 'all' | '7days' | '30days' | '90days' | 'custom'
const selectedPreset = ref<DatePreset>('all')
const customStartDate = ref('')
const customEndDate = ref('')

// Active Tab
type TabType = 'sales' | 'transactions' | 'debts'
const activeTab = ref<TabType>('sales')

// Data States
const summary = ref<CreatorEarningsSummary | null>(null)
const isSummaryLoading = ref(false)
const summaryError = ref<string | null>(null)

// Sales Tab State
const sales = ref<CreatorSaleItem[]>([])
const salesMeta = ref<EarningsPaginatedMeta | null>(null)
const isSalesLoading = ref(false)
const salesError = ref<string | null>(null)
const salesStatusFilter = ref<string>('all')
const salesPage = ref(1)

// Transactions Tab State
const transactions = ref<CreatorTransactionItem[]>([])
const transactionsMeta = ref<EarningsPaginatedMeta | null>(null)
const isTransactionsLoading = ref(false)
const transactionsError = ref<string | null>(null)
const transactionsTypeFilter = ref<string>('all')
const transactionsPage = ref(1)

// Debts Tab State
const debts = ref<CreatorDebtItem[]>([])
const debtsMeta = ref<EarningsPaginatedMeta | null>(null)
const isDebtsLoading = ref(false)
const debtsError = ref<string | null>(null)
const debtsTypeFilter = ref<string>('all')
const debtsPage = ref(1)

// Computed active date range strings (Y-m-d)
const effectiveDateRange = computed(() => {
  const now = new Date()
  const formatDate = (d: Date) => {
    const year = d.getFullYear()
    const month = String(d.getMonth() + 1).padStart(2, '0')
    const day = String(d.getDate()).padStart(2, '0')
    return `${year}-${month}-${day}`
  }

  if (selectedPreset.value === '7days') {
    const start = new Date()
    start.setDate(now.getDate() - 7)
    return { start_date: formatDate(start), end_date: formatDate(now) }
  }
  if (selectedPreset.value === '30days') {
    const start = new Date()
    start.setDate(now.getDate() - 30)
    return { start_date: formatDate(start), end_date: formatDate(now) }
  }
  if (selectedPreset.value === '90days') {
    const start = new Date()
    start.setDate(now.getDate() - 90)
    return { start_date: formatDate(start), end_date: formatDate(now) }
  }
  if (selectedPreset.value === 'custom') {
    return {
      start_date: customStartDate.value || undefined,
      end_date: customEndDate.value || undefined,
    }
  }
  return { start_date: undefined, end_date: undefined }
})

// Fetch Summary
async function loadSummary() {
  isSummaryLoading.value = true
  summaryError.value = null
  try {
    const res = await CreatorEarningsService.getSummary({
      start_date: effectiveDateRange.value.start_date,
      end_date: effectiveDateRange.value.end_date,
    })
    summary.value = res.data
  } catch (err: unknown) {
    summaryError.value = getErrorMessage(
      err,
      'Không thể tải số liệu tổng quan thu nhập. Vui lòng thử lại.'
    )
  } finally {
    isSummaryLoading.value = false
  }
}

// Fetch VIP Sales
async function loadSales(page = 1) {
  isSalesLoading.value = true
  salesError.value = null
  salesPage.value = page
  try {
    const res = await CreatorEarningsService.getSales({
      page,
      per_page: 15,
      status: salesStatusFilter.value !== 'all' ? salesStatusFilter.value : undefined,
      start_date: effectiveDateRange.value.start_date,
      end_date: effectiveDateRange.value.end_date,
    })
    sales.value = res.data || []
    salesMeta.value = res.meta || null
  } catch (err: unknown) {
    salesError.value = getErrorMessage(
      err,
      'Không thể tải lịch sử bán truyện VIP. Vui lòng thử lại.'
    )
  } finally {
    isSalesLoading.value = false
  }
}

// Fetch Transactions
async function loadTransactions(page = 1) {
  isTransactionsLoading.value = true
  transactionsError.value = null
  transactionsPage.value = page
  try {
    const res = await CreatorEarningsService.getTransactions({
      page,
      per_page: 15,
      type: transactionsTypeFilter.value !== 'all' ? transactionsTypeFilter.value : undefined,
      start_date: effectiveDateRange.value.start_date,
      end_date: effectiveDateRange.value.end_date,
    })
    transactions.value = res.data || []
    transactionsMeta.value = res.meta || null
  } catch (err: unknown) {
    transactionsError.value = getErrorMessage(
      err,
      'Không thể tải lịch sử biến động doanh thu. Vui lòng thử lại.'
    )
  } finally {
    isTransactionsLoading.value = false
  }
}

// Fetch Debts
async function loadDebts(page = 1) {
  isDebtsLoading.value = true
  debtsError.value = null
  debtsPage.value = page
  try {
    const res = await CreatorEarningsService.getDebts({
      page,
      per_page: 15,
      type: debtsTypeFilter.value !== 'all' ? debtsTypeFilter.value : undefined,
      start_date: effectiveDateRange.value.start_date,
      end_date: effectiveDateRange.value.end_date,
    })
    debts.value = res.data || []
    debtsMeta.value = res.meta || null
  } catch (err: unknown) {
    debtsError.value = getErrorMessage(
      err,
      'Không thể tải lịch sử nợ tài chính. Vui lòng thử lại.'
    )
  } finally {
    isDebtsLoading.value = false
  }
}

// Reload current active tab data
function loadActiveTabData() {
  if (activeTab.value === 'sales') {
    loadSales(1)
  } else if (activeTab.value === 'transactions') {
    loadTransactions(1)
  } else if (activeTab.value === 'debts') {
    loadDebts(1)
  }
}

// Full refresh
function refreshAll() {
  loadSummary()
  loadActiveTabData()
}

// Watchers
function handlePresetChange(preset: DatePreset) {
  selectedPreset.value = preset
  if (preset !== 'custom') {
    refreshAll()
  }
}

function applyCustomDateFilter() {
  if (selectedPreset.value === 'custom') {
    refreshAll()
  }
}

watch(activeTab, () => {
  loadActiveTabData()
})

watch(salesStatusFilter, () => {
  loadSales(1)
})

watch(transactionsTypeFilter, () => {
  loadTransactions(1)
})

watch(debtsTypeFilter, () => {
  loadDebts(1)
})

onMounted(() => {
  refreshAll()
})

const failedSaleCoverIds = ref<Set<number>>(new Set())

function resolveComicCoverUrl(comic?: { cover_url?: string | null; cover_path?: string | null } | null): string | null {
  const raw = comic?.cover_url || comic?.cover_path
  if (!raw) return null
  if (raw.startsWith('http://localhost/storage/')) {
    return raw.replace('http://localhost/storage/', '/storage/')
  }
  if (raw.startsWith('http://127.0.0.1/storage/')) {
    return raw.replace('http://127.0.0.1/storage/', '/storage/')
  }
  if (raw.startsWith('http://') || raw.startsWith('https://') || raw.startsWith('/')) {
    return raw
  }
  const clean = raw.replace(/^\/+/, '')
  return clean.startsWith('storage/') ? `/${clean}` : `/storage/${clean}`
}

function handleSaleCoverError(saleId: number) {
  failedSaleCoverIds.value = new Set([...failedSaleCoverIds.value, saleId])
}

// Formatting Helpers
function formatCoin(amount?: number | null): string {
  if (amount === undefined || amount === null) return '0'
  return new Intl.NumberFormat('vi-VN').format(amount)
}

function formatShareRate(rate: number): string {
  // Rate in basis points (e.g. 7000 = 70%)
  const percentage = rate / 100
  return `${percentage}%`
}

function formatDate(dateStr?: string | null): string {
  if (!dateStr) return '—'
  try {
    const d = new Date(dateStr)
    return d.toLocaleString('vi-VN', {
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    })
  } catch {
    return dateStr
  }
}
</script>

<template>
  <CreatorLayout>
    <div class="creator-earnings-page">
      <!-- Page Header -->
      <header class="earnings-header">
        <div class="header-titles">
          <h1 class="page-title">Doanh thu & Tổng quan Tài chính</h1>
          <p class="page-subtitle">
            Theo dõi chi tiết doanh thu từ bán truyện VIP, các khoản nợ, khấu trừ tự động và số dư khả dụng.
          </p>
        </div>
        <div class="header-actions">
          <button
            type="button"
            class="refresh-btn"
            :disabled="isSummaryLoading"
            title="Làm mới dữ liệu"
            @click="refreshAll"
          >
            <span class="refresh-icon" :class="{ spinning: isSummaryLoading }"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i></span>
            <span>Làm mới</span>
          </button>
        </div>
      </header>

      <!-- Date Filter Bar -->
      <section class="filter-bar-card" aria-label="Bộ lọc khoảng thời gian">
        <div class="presets-group">
          <span class="filter-label">Khoảng thời gian:</span>
          <button
            type="button"
            class="preset-chip"
            :class="{ active: selectedPreset === 'all' }"
            @click="handlePresetChange('all')"
          >
            Tất cả
          </button>
          <button
            type="button"
            class="preset-chip"
            :class="{ active: selectedPreset === '7days' }"
            @click="handlePresetChange('7days')"
          >
            7 ngày qua
          </button>
          <button
            type="button"
            class="preset-chip"
            :class="{ active: selectedPreset === '30days' }"
            @click="handlePresetChange('30days')"
          >
            30 ngày qua
          </button>
          <button
            type="button"
            class="preset-chip"
            :class="{ active: selectedPreset === '90days' }"
            @click="handlePresetChange('90days')"
          >
            90 ngày qua
          </button>
          <button
            type="button"
            class="preset-chip"
            :class="{ active: selectedPreset === 'custom' }"
            @click="handlePresetChange('custom')"
          >
            Tùy chọn
          </button>
        </div>

        <!-- Custom Date Range Inputs -->
        <div v-if="selectedPreset === 'custom'" class="custom-date-inputs">
          <div class="date-input-field">
            <label for="start-date" class="input-sublabel">Từ ngày:</label>
            <input
              id="start-date"
              v-model="customStartDate"
              type="date"
              class="date-input"
            />
          </div>
          <div class="date-input-field">
            <label for="end-date" class="input-sublabel">Đến ngày:</label>
            <input
              id="end-date"
              v-model="customEndDate"
              type="date"
              class="date-input"
            />
          </div>
          <button
            type="button"
            class="apply-filter-btn"
            @click="applyCustomDateFilter"
          >
            Áp dụng
          </button>
        </div>
      </section>

      <!-- Error State for Summary -->
      <div v-if="summaryError" class="alert-box alert-error" role="alert">
        <span class="alert-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span class="alert-text">{{ summaryError }}</span>
        <button type="button" class="retry-btn" @click="loadSummary">Thử lại</button>
      </div>

      <!-- Inconsistency Alert if Net Revenue is Negative -->
      <div v-if="summary?.has_data_inconsistency || (summary?.net_creator_revenue ?? 0) < 0" class="alert-box alert-warning" role="alert">
        <span class="alert-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span class="alert-text">
          Lưu ý: Doanh thu thực nhận ròng trong kỳ này đang âm ({{ formatCoin(summary?.net_creator_revenue) }} Coin) do số tiền thu hồi/hoàn tiền vượt quá doanh thu phát sinh trong khoảng thời gian đã chọn.
        </span>
      </div>

      <!-- Financial Overview Metric Cards -->
      <section class="overview-metrics-grid" aria-label="Chỉ số tài chính tổng quan">
        <!-- 1. Gross Revenue -->
        <div class="metric-card gross-card">
          <div class="metric-icon-wrap"><i class="fa-solid fa-coins" aria-hidden="true"></i></div>
          <div class="metric-content">
            <span class="metric-title">Doanh thu người sáng tác gộp</span>
            <div class="metric-value-wrap">
              <span class="metric-value">{{ formatCoin(summary?.gross_creator_revenue) }}</span>
              <span class="metric-unit">Coin</span>
            </div>
            <p class="metric-hint">Tổng phần chia cho người sáng tác từ người đọc mua VIP</p>
          </div>
        </div>

        <!-- 2. Clawback / Reversal -->
        <div class="metric-card clawback-card">
          <div class="metric-icon-wrap"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i></div>
          <div class="metric-content">
            <span class="metric-title">Doanh thu đã thu hồi</span>
            <div class="metric-value-wrap text-danger">
              <span class="metric-value">-{{ formatCoin(summary?.refunded_creator_revenue) }}</span>
              <span class="metric-unit">Coin</span>
            </div>
            <p class="metric-hint">
              Thu hồi ví: {{ formatCoin(summary?.creator_clawback_amount) }} Coin | Ghi nợ: {{ formatCoin(summary?.creator_debt_created) }} Coin
            </p>
          </div>
        </div>

        <!-- 3. Net Revenue -->
        <div class="metric-card net-card" :class="{ 'has-negative-net': (summary?.net_creator_revenue ?? 0) < 0 }">
          <div class="metric-icon-wrap"><i class="fa-solid fa-crown" aria-hidden="true"></i></div>
          <div class="metric-content">
            <span class="metric-title">Doanh thu thực nhận ròng</span>
            <div class="metric-value-wrap" :class="(summary?.net_creator_revenue ?? 0) < 0 ? 'text-danger' : 'text-success'">
              <span class="metric-value">{{ formatCoin(summary?.net_creator_revenue) }}</span>
              <span class="metric-unit">Coin</span>
            </div>
            <p class="metric-hint">Doanh thu người sáng tác sau khi trừ các khoản đã thu hồi</p>
          </div>
        </div>

        <!-- 4. Available Wallet Balance -->
        <div class="metric-card wallet-card">
          <div class="metric-icon-wrap"><i class="fa-solid fa-wallet" aria-hidden="true"></i></div>
          <div class="metric-content">
            <span class="metric-title">Coin khả dụng trong ví</span>
            <div class="metric-value-wrap text-primary">
              <span class="metric-value">{{ formatCoin(summary?.wallet_balance) }}</span>
              <span class="metric-unit">Coin</span>
            </div>
            <p class="metric-hint">
              Số dư ví hiện tại ·
              <RouterLink to="/wallet" class="wallet-nav-link">Đi đến Ví Coin <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></RouterLink>
            </p>
          </div>
        </div>

        <!-- 5. Current Debt Balance -->
        <div
          class="metric-card debt-card"
          :class="{ 'has-debt': (summary?.current_debt ?? 0) > 0 }"
        >
          <div class="metric-icon-wrap"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></div>
          <div class="metric-content">
            <span class="metric-title">Nợ của người sáng tác hiện tại</span>
            <div class="metric-value-wrap" :class="(summary?.current_debt ?? 0) > 0 ? 'text-warning' : ''">
              <span class="metric-value">{{ formatCoin(summary?.current_debt) }}</span>
              <span class="metric-unit">Coin</span>
            </div>
            <p class="metric-hint">Khoản nợ chưa được khấu trừ từ doanh thu tương lai</p>
          </div>
        </div>

        <!-- 6. Debt Recovered -->
        <div class="metric-card recovered-card">
          <div class="metric-icon-wrap"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></div>
          <div class="metric-content">
            <span class="metric-title">Nợ đã được thu hồi</span>
            <div class="metric-value-wrap text-info">
              <span class="metric-value">{{ formatCoin(summary?.total_debt_recovered) }}</span>
              <span class="metric-unit">Coin</span>
            </div>
            <p class="metric-hint">Khoản nợ đã được cấn trừ tự động từ doanh thu bán truyện mới</p>
          </div>
        </div>
      </section>

      <!-- Main Tabs Section -->
      <section class="dashboard-tabs-section">
        <!-- Tabs Header -->
        <div class="tabs-header-bar">
          <div class="tabs-nav" role="tablist">
            <button
              type="button"
              class="tab-btn"
              :class="{ active: activeTab === 'sales' }"
              role="tab"
              :aria-selected="activeTab === 'sales'"
              @click="activeTab = 'sales'"
            >
              <span class="tab-icon"><i class="fa-solid fa-cart-shopping" aria-hidden="true"></i></span>
              <span>Lịch sử bán truyện VIP</span>
              <span v-if="salesMeta?.total" class="tab-badge">{{ salesMeta.total }}</span>
            </button>

            <button
              type="button"
              class="tab-btn"
              :class="{ active: activeTab === 'transactions' }"
              role="tab"
              :aria-selected="activeTab === 'transactions'"
              @click="activeTab = 'transactions'"
            >
              <span class="tab-icon"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
              <span>Lịch sử biến động doanh thu</span>
              <span v-if="transactionsMeta?.total" class="tab-badge">{{ transactionsMeta.total }}</span>
            </button>

            <button
              type="button"
              class="tab-btn"
              :class="{ active: activeTab === 'debts' }"
              role="tab"
              :aria-selected="activeTab === 'debts'"
              @click="activeTab = 'debts'"
            >
              <span class="tab-icon"><i class="fa-solid fa-clipboard" aria-hidden="true"></i></span>
              <span>Sổ nợ tài chính</span>
              <span v-if="debtsMeta?.total" class="tab-badge">{{ debtsMeta.total }}</span>
            </button>
          </div>
        </div>

        <!-- Tab 1: VIP Sales History -->
        <div v-if="activeTab === 'sales'" class="tab-content-panel">
          <!-- Tab Sub-filter -->
          <div class="tab-filter-row">
            <div class="filter-select-wrap">
              <label for="sales-status-select" class="filter-sublabel">Trạng thái:</label>
              <select id="sales-status-select" v-model="salesStatusFilter" class="select-control">
                <option value="all">Tất cả trạng thái</option>
                <option value="settled">Hoạt động (Đã ghi nhận)</option>
                <option value="refunded">Đã hoàn tiền</option>
              </select>
            </div>
            <div v-if="salesMeta" class="records-count">
              Tìm thấy {{ salesMeta.total }} lượt mua
            </div>
          </div>

          <!-- Error State -->
          <div v-if="salesError" class="alert-box alert-error">
            <span>{{ salesError }}</span>
            <button type="button" class="retry-btn" @click="loadSales(salesPage)">Thử lại</button>
          </div>

          <!-- Loading State -->
          <div v-if="isSalesLoading" class="loading-state">
            <div class="spinner"></div>
            <span>Đang tải lịch sử bán truyện...</span>
          </div>

          <!-- Table Content -->
          <div v-else-if="sales.length > 0" class="table-responsive">
            <table class="earnings-table">
              <thead>
                <tr>
                  <th>Thời gian</th>
                  <th>Truyện VIP</th>
                  <th>Người đọc</th>
                  <th class="text-right">Giá người đọc trả</th>
                  <th class="text-center">Tỷ lệ người sáng tác</th>
                  <th class="text-right">Doanh thu người sáng tác</th>
                  <th class="text-center">Trạng thái</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in sales" :key="item.id">
                  <td class="date-cell">{{ formatDate(item.purchased_at) }}</td>
                  <td>
                    <div class="comic-cell">
                      <img
                        v-if="resolveComicCoverUrl(item.comic) && !failedSaleCoverIds.has(item.id)"
                        :src="resolveComicCoverUrl(item.comic) || ''"
                        :alt="item.comic?.title || 'Ảnh bìa truyện'"
                        class="comic-thumb"
                        loading="lazy"
                        @error="handleSaleCoverError(item.id)"
                      />
                      <div v-else class="comic-thumb-fallback" aria-hidden="true"><i class="fa-solid fa-book-open" aria-hidden="true"></i></div>
                      <RouterLink
                        v-if="item.comic"
                        :to="`/comics/${item.comic.slug}`"
                        class="comic-link"
                      >
                        {{ item.comic.title }}
                      </RouterLink>
                      <span v-else class="text-muted">Truyện không tồn tại</span>
                    </div>
                  </td>
                  <td>
                    <span v-if="item.reader" class="reader-cell">
                      <i class="fa-solid fa-user" aria-hidden="true"></i> {{ item.reader.name }}
                    </span>
                    <span v-else class="text-muted">—</span>
                  </td>
                  <td class="text-right font-medium">
                    {{ formatCoin(item.gross_amount) }} Coin
                  </td>
                  <td class="text-center text-muted">
                    {{ formatShareRate(item.creator_share_rate) }}
                  </td>
                  <td class="text-right font-bold text-success">
                    +{{ formatCoin(item.creator_amount) }} Coin
                  </td>
                  <td class="text-center">
                    <span
                      class="status-pill"
                      :class="item.status === 'settled' ? 'pill-success' : 'pill-danger'"
                    >
                      {{ item.status === 'settled' ? 'Thành công' : 'Đã hoàn tiền' }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Empty State -->
          <div v-else class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-cart-shopping" aria-hidden="true"></i></div>
            <h3 class="empty-title">Chưa có lượt mua truyện VIP nào</h3>
            <p class="empty-desc">
              Khi người đọc mở khóa các bộ truyện VIP của bạn, doanh thu phân bổ sẽ hiển thị chi tiết tại đây.
            </p>
          </div>

          <!-- Pagination -->
          <div v-if="salesMeta && salesMeta.last_page > 1" class="pagination-bar">
            <button
              type="button"
              class="page-btn"
              :disabled="salesPage <= 1"
              @click="loadSales(salesPage - 1)"
            >
              <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Trước
            </button>
            <span class="page-indicator">
              Trang {{ salesMeta.current_page }} / {{ salesMeta.last_page }}
            </span>
            <button
              type="button"
              class="page-btn"
              :disabled="salesPage >= salesMeta.last_page"
              @click="loadSales(salesPage + 1)"
            >
              Sau <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
          </div>
        </div>

        <!-- Tab 2: Transactions History -->
        <div v-if="activeTab === 'transactions'" class="tab-content-panel">
          <!-- Tab Sub-filter -->
          <div class="tab-filter-row">
            <div class="filter-select-wrap">
              <label for="tx-type-select" class="filter-sublabel">Loại giao dịch:</label>
              <select id="tx-type-select" v-model="transactionsTypeFilter" class="select-control">
                <option value="all">Tất cả giao dịch</option>
                <option value="creator_revenue">Doanh thu nhận (+)</option>
                <option value="creator_clawback">Thu hồi hoàn tiền (-)</option>
              </select>
            </div>
            <div v-if="transactionsMeta" class="records-count">
              Tìm thấy {{ transactionsMeta.total }} giao dịch
            </div>
          </div>

          <!-- Error State -->
          <div v-if="transactionsError" class="alert-box alert-error">
            <span>{{ transactionsError }}</span>
            <button type="button" class="retry-btn" @click="loadTransactions(transactionsPage)">Thử lại</button>
          </div>

          <!-- Loading State -->
          <div v-if="isTransactionsLoading" class="loading-state">
            <div class="spinner"></div>
            <span>Đang tải biến động doanh thu...</span>
          </div>

          <!-- Table Content -->
          <div v-else-if="transactions.length > 0" class="table-responsive">
            <table class="earnings-table">
              <thead>
                <tr>
                  <th>Thời gian</th>
                  <th>Loại biến động</th>
                  <th>Truyện liên quan</th>
                  <th class="text-right">Số Coin</th>
                  <th class="text-right">Số dư trước <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> sau</th>
                  <th>Mô tả chi tiết</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in transactions" :key="item.id">
                  <td class="date-cell">{{ formatDate(item.created_at) }}</td>
                  <td>
                    <span
                      class="status-pill"
                      :class="item.type === 'creator_revenue' ? 'pill-success' : 'pill-danger'"
                    >
                      {{ item.type === 'creator_revenue' ? '+ Doanh thu VIP' : '- Thu hồi ví' }}
                    </span>
                  </td>
                  <td>
                    <RouterLink
                      v-if="item.comic"
                      :to="`/comics/${item.comic.slug}`"
                      class="comic-link"
                    >
                      {{ item.comic.title }}
                    </RouterLink>
                    <span v-else class="text-muted">—</span>
                  </td>
                  <td
                    class="text-right font-bold"
                    :class="item.type === 'creator_revenue' ? 'text-success' : 'text-danger'"
                  >
                    {{ item.type === 'creator_revenue' ? '+' : '-' }}{{ formatCoin(item.amount) }} Coin
                  </td>
                  <td class="text-right font-mono text-muted">
                    {{ formatCoin(item.balance_before) }} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> {{ formatCoin(item.balance_after) }}
                  </td>
                  <td class="desc-cell">{{ item.description }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Empty State -->
          <div v-else class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-coins" aria-hidden="true"></i></div>
            <h3 class="empty-title">Chưa có giao dịch doanh thu nào</h3>
            <p class="empty-desc">
              Các giao dịch ghi nhận doanh thu và thu hồi (clawback) từ ví sẽ được lưu trữ bất biến tại đây.
            </p>
          </div>

          <!-- Pagination -->
          <div v-if="transactionsMeta && transactionsMeta.last_page > 1" class="pagination-bar">
            <button
              type="button"
              class="page-btn"
              :disabled="transactionsPage <= 1"
              @click="loadTransactions(transactionsPage - 1)"
            >
              <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Trước
            </button>
            <span class="page-indicator">
              Trang {{ transactionsMeta.current_page }} / {{ transactionsMeta.last_page }}
            </span>
            <button
              type="button"
              class="page-btn"
              :disabled="transactionsPage >= transactionsMeta.last_page"
              @click="loadTransactions(transactionsPage + 1)"
            >
              Sau <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
          </div>
        </div>

        <!-- Tab 3: Debt Ledger History -->
        <div v-if="activeTab === 'debts'" class="tab-content-panel">
          <!-- Tab Sub-filter -->
          <div class="tab-filter-row">
            <div class="filter-select-wrap">
              <label for="debt-type-select" class="filter-sublabel">Loại biến động nợ:</label>
              <select id="debt-type-select" v-model="debtsTypeFilter" class="select-control">
                <option value="all">Tất cả biến động nợ</option>
                <option value="debt_incurred">Khoản nợ phát sinh (+)</option>
                <option value="debt_recovered">Khoản nợ đã thu hồi (-)</option>
              </select>
            </div>
            <div v-if="debtsMeta" class="records-count">
              Tìm thấy {{ debtsMeta.total }} bản ghi nợ
            </div>
          </div>

          <!-- Error State -->
          <div v-if="debtsError" class="alert-box alert-error">
            <span>{{ debtsError }}</span>
            <button type="button" class="retry-btn" @click="loadDebts(debtsPage)">Thử lại</button>
          </div>

          <!-- Loading State -->
          <div v-if="isDebtsLoading" class="loading-state">
            <div class="spinner"></div>
            <span>Đang tải sổ nợ tài chính...</span>
          </div>

          <!-- Table Content -->
          <div v-else-if="debts.length > 0" class="table-responsive">
            <table class="earnings-table">
              <thead>
                <tr>
                  <th>Thời gian</th>
                  <th>Phân loại nợ</th>
                  <th>Truyện liên quan</th>
                  <th class="text-right">Biến động nợ</th>
                  <th class="text-right">Số nợ trước <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> sau</th>
                  <th>Mô tả chi tiết</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in debts" :key="item.id">
                  <td class="date-cell">{{ formatDate(item.created_at) }}</td>
                  <td>
                    <span
                      class="status-pill"
                      :class="item.type === 'debt_incurred' ? 'pill-warning' : 'pill-info'"
                    >
                      {{ item.type === 'debt_incurred' ? 'Nợ phát sinh' : 'Đã thu hồi nợ' }}
                    </span>
                  </td>
                  <td>
                    <RouterLink
                      v-if="item.comic"
                      :to="`/comics/${item.comic.slug}`"
                      class="comic-link"
                    >
                      {{ item.comic.title }}
                    </RouterLink>
                    <span v-else class="text-muted">—</span>
                  </td>
                  <td
                    class="text-right font-bold"
                    :class="item.type === 'debt_incurred' ? 'text-warning' : 'text-info'"
                  >
                    {{ item.type === 'debt_incurred' ? '+' : '-' }}{{ formatCoin(item.amount) }} Coin
                  </td>
                  <td class="text-right font-mono text-muted">
                    {{ formatCoin(item.debt_before) }} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> {{ formatCoin(item.debt_after) }}
                  </td>
                  <td class="desc-cell">{{ item.description }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Empty State -->
          <div v-else class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></div>
            <h3 class="empty-title">Không có ghi nhận nợ tài chính nào</h3>
            <p class="empty-desc">
              Tác giả không có khoản nợ nào cần thu hồi. Trạng thái tài chính hoàn toàn an toàn và lành mạnh!
            </p>
          </div>

          <!-- Pagination -->
          <div v-if="debtsMeta && debtsMeta.last_page > 1" class="pagination-bar">
            <button
              type="button"
              class="page-btn"
              :disabled="debtsPage <= 1"
              @click="loadDebts(debtsPage - 1)"
            >
              <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Trước
            </button>
            <span class="page-indicator">
              Trang {{ debtsMeta.current_page }} / {{ debtsMeta.last_page }}
            </span>
            <button
              type="button"
              class="page-btn"
              :disabled="debtsPage >= debtsMeta.last_page"
              @click="loadDebts(debtsPage + 1)"
            >
              Sau <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
          </div>
        </div>
      </section>
    </div>
  </CreatorLayout>
</template>

<style scoped>
.creator-earnings-page {
  display: flex;
  flex-direction: column;
  gap: 24px;
}

/* Header */
.earnings-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 16px;
}

.page-title {
  font-size: 1.5rem;
  font-weight: 700;
  color: var(--color-text, #f8fafc);
  margin: 0 0 6px 0;
}

.page-subtitle {
  font-size: 0.9rem;
  color: var(--color-text-muted, #94a3b8);
  margin: 0;
}

.refresh-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: var(--color-bg-card, #1e293b);
  border: 1px solid var(--color-border, #334155);
  color: var(--color-text, #f8fafc);
  padding: 8px 16px;
  border-radius: 8px;
  font-size: 0.875rem;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.2s ease;
}

.refresh-btn:hover:not(:disabled) {
  background: var(--color-bg-hover, #334155);
  border-color: var(--color-primary, #38bdf8);
}

.refresh-icon.spinning {
  animation: spin 1s linear infinite;
}

@keyframes spin {
  from { transform: rotate(0deg); }
  to { transform: rotate(360deg); }
}

/* Date Filter Bar */
.filter-bar-card {
  background: var(--color-bg-card, #1e293b);
  border: 1px solid var(--color-border, #334155);
  border-radius: 12px;
  padding: 16px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.presets-group {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.filter-label {
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--color-text-muted, #94a3b8);
  margin-right: 4px;
}

.preset-chip {
  background: var(--color-bg, #0f172a);
  border: 1px solid var(--color-border, #334155);
  color: var(--color-text-muted, #94a3b8);
  padding: 6px 14px;
  border-radius: 20px;
  font-size: 0.8125rem;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.2s ease;
}

.preset-chip:hover {
  color: var(--color-text, #f8fafc);
  border-color: var(--color-primary, #38bdf8);
}

.preset-chip.active {
  background: var(--color-primary, #38bdf8);
  color: #0f172a;
  border-color: var(--color-primary, #38bdf8);
  font-weight: 600;
}

.custom-date-inputs {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 14px;
  padding-top: 10px;
  border-top: 1px solid var(--color-border, #334155);
}

.date-input-field {
  display: flex;
  align-items: center;
  gap: 8px;
}

.input-sublabel {
  font-size: 0.8125rem;
  color: var(--color-text-muted, #94a3b8);
}

.date-input {
  background: var(--color-bg, #0f172a);
  border: 1px solid var(--color-border, #334155);
  color: var(--color-text, #f8fafc);
  padding: 6px 12px;
  border-radius: 6px;
  font-size: 0.8125rem;
}

.apply-filter-btn {
  background: var(--color-primary, #38bdf8);
  color: #0f172a;
  border: none;
  padding: 6px 16px;
  border-radius: 6px;
  font-size: 0.8125rem;
  font-weight: 600;
  cursor: pointer;
  transition: opacity 0.2s;
}

.apply-filter-btn:hover {
  opacity: 0.9;
}

/* Alert Box */
.alert-box {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 12px 18px;
  border-radius: 8px;
  font-size: 0.875rem;
}

.alert-error {
  background: rgba(239, 68, 68, 0.15);
  border: 1px solid rgba(239, 68, 68, 0.4);
  color: #fca5a5;
}

.alert-warning {
  background: rgba(245, 158, 11, 0.15);
  border: 1px solid rgba(245, 158, 11, 0.4);
  color: #fde68a;
}

.retry-btn {
  margin-left: auto;
  background: transparent;
  border: 1px solid currentColor;
  color: inherit;
  padding: 4px 10px;
  border-radius: 4px;
  font-size: 0.8rem;
  cursor: pointer;
}

/* Metric Cards Grid */
.overview-metrics-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
  gap: 16px;
}

.metric-card {
  background: var(--color-bg-card, #1e293b);
  border: 1px solid var(--color-border, #334155);
  border-radius: 12px;
  padding: 20px;
  display: flex;
  gap: 16px;
  transition: transform 0.2s, border-color 0.2s;
}

.metric-card:hover {
  transform: translateY(-2px);
  border-color: rgba(56, 189, 248, 0.4);
}

.metric-card.has-debt {
  border-color: rgba(245, 158, 11, 0.6);
  background: rgba(245, 158, 11, 0.05);
}

.metric-card.has-negative-net {
  border-color: rgba(239, 68, 68, 0.6);
  background: rgba(239, 68, 68, 0.05);
}

.metric-icon-wrap {
  font-size: 1.75rem;
  width: 44px;
  height: 44px;
  border-radius: 10px;
  background: var(--color-bg, #0f172a);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.metric-content {
  display: flex;
  flex-direction: column;
  gap: 4px;
  flex-grow: 1;
}

.metric-title {
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--color-text-muted, #94a3b8);
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

.metric-value-wrap {
  display: flex;
  align-items: baseline;
  gap: 6px;
}

.metric-value {
  font-size: 1.5rem;
  font-weight: 700;
  color: var(--color-text, #f8fafc);
}

.metric-unit {
  font-size: 0.8125rem;
  color: var(--color-text-muted, #94a3b8);
  font-weight: 500;
}

.metric-hint {
  font-size: 0.75rem;
  color: var(--color-text-muted, #94a3b8);
  margin: 2px 0 0 0;
  line-height: 1.35;
}

.wallet-nav-link {
  color: var(--color-primary, #38bdf8);
  text-decoration: underline;
  font-weight: 500;
}

.text-success { color: #34d399 !important; }
.text-danger { color: #f87171 !important; }
.text-warning { color: #fbbf24 !important; }
.text-info { color: #38bdf8 !important; }
.text-primary { color: #38bdf8 !important; }
.text-muted { color: var(--color-text-muted, #94a3b8); }

/* Tabs Section */
.dashboard-tabs-section {
  background: var(--color-bg-card, #1e293b);
  border: 1px solid var(--color-border, #334155);
  border-radius: 12px;
  overflow: hidden;
}

.tabs-header-bar {
  border-bottom: 1px solid var(--color-border, #334155);
  padding: 0 16px;
  background: rgba(15, 23, 42, 0.4);
}

.tabs-nav {
  display: flex;
  gap: 8px;
  overflow-x: auto;
}

.tab-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 16px 18px;
  background: transparent;
  border: none;
  border-bottom: 3px solid transparent;
  color: var(--color-text-muted, #94a3b8);
  font-size: 0.9rem;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.2s ease;
}

.tab-btn:hover {
  color: var(--color-text, #f8fafc);
}

.tab-btn.active {
  color: var(--color-primary, #38bdf8);
  border-bottom-color: var(--color-primary, #38bdf8);
}

.tab-badge {
  background: var(--color-bg, #0f172a);
  border: 1px solid var(--color-border, #334155);
  color: var(--color-text-muted, #94a3b8);
  padding: 2px 8px;
  border-radius: 12px;
  font-size: 0.75rem;
}

.tab-btn.active .tab-badge {
  background: rgba(56, 189, 248, 0.2);
  color: var(--color-primary, #38bdf8);
  border-color: rgba(56, 189, 248, 0.4);
}

.tab-content-panel {
  padding: 20px;
}

/* Tab Filter Row */
.tab-filter-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 16px;
}

.filter-select-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-sublabel {
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--color-text-muted, #94a3b8);
}

.select-control {
  background: var(--color-bg, #0f172a);
  border: 1px solid var(--color-border, #334155);
  color: var(--color-text, #f8fafc);
  padding: 6px 12px;
  border-radius: 6px;
  font-size: 0.8125rem;
}

.records-count {
  font-size: 0.8125rem;
  color: var(--color-text-muted, #94a3b8);
}

/* Loading State */
.loading-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  padding: 48px 16px;
  color: var(--color-text-muted, #94a3b8);
}

.spinner {
  width: 32px;
  height: 32px;
  border: 3px solid rgba(56, 189, 248, 0.2);
  border-top-color: var(--color-primary, #38bdf8);
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

/* Table */
.table-responsive {
  overflow-x: auto;
}

.earnings-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.875rem;
  text-align: left;
}

.earnings-table th {
  background: rgba(15, 23, 42, 0.6);
  color: var(--color-text-muted, #94a3b8);
  font-weight: 600;
  padding: 12px 16px;
  border-bottom: 1px solid var(--color-border, #334155);
  white-space: nowrap;
}

.earnings-table td {
  padding: 14px 16px;
  border-bottom: 1px solid rgba(51, 65, 85, 0.5);
  color: var(--color-text, #f8fafc);
  vertical-align: middle;
}

.earnings-table tbody tr:hover {
  background: rgba(56, 189, 248, 0.04);
}

.text-right { text-align: right; }
.text-center { text-align: center; }
.font-medium { font-weight: 500; }
.font-bold { font-weight: 700; }
.font-mono { font-family: monospace; font-size: 0.8125rem; }

.date-cell {
  white-space: nowrap;
  color: var(--color-text-muted, #94a3b8);
  font-size: 0.8125rem;
}

.comic-cell {
  display: flex;
  align-items: center;
  gap: 10px;
}

.comic-thumb {
  width: 32px;
  height: 42px;
  object-fit: cover;
  border-radius: 4px;
  flex-shrink: 0;
  background-color: var(--color-bg-elevated, #1e293b);
}

.comic-thumb-fallback {
  width: 32px;
  height: 42px;
  border-radius: 4px;
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 14px;
  background-color: var(--color-bg-elevated, #1e293b);
  border: 1px solid var(--color-border, #334155);
}

.comic-link {
  color: var(--color-text, #f8fafc);
  font-weight: 600;
  text-decoration: none;
  transition: color 0.2s;
}

.comic-link:hover {
  color: var(--color-primary, #38bdf8);
}

.reader-cell {
  font-size: 0.8125rem;
  color: var(--color-text, #f8fafc);
}

.desc-cell {
  color: var(--color-text-muted, #94a3b8);
  font-size: 0.8125rem;
  max-width: 300px;
}

/* Status Pills */
.status-pill {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 12px;
  font-size: 0.75rem;
  font-weight: 600;
  white-space: nowrap;
}

.pill-success {
  background: rgba(52, 211, 153, 0.15);
  color: #34d399;
}

.pill-danger {
  background: rgba(239, 68, 68, 0.15);
  color: #f87171;
}

.pill-warning {
  background: rgba(245, 158, 11, 0.15);
  color: #fbbf24;
}

.pill-info {
  background: rgba(56, 189, 248, 0.15);
  color: #38bdf8;
}

/* Empty State */
.empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 48px 16px;
  text-align: center;
}

.empty-icon {
  font-size: 2.5rem;
  margin-bottom: 12px;
}

.empty-title {
  font-size: 1.1rem;
  font-weight: 600;
  color: var(--color-text, #f8fafc);
  margin: 0 0 6px 0;
}

.empty-desc {
  font-size: 0.875rem;
  color: var(--color-text-muted, #94a3b8);
  max-width: 460px;
  margin: 0;
}

/* Pagination */
.pagination-bar {
  display: flex;
  justify-content: center;
  align-items: center;
  gap: 16px;
  padding-top: 20px;
  margin-top: 10px;
  border-top: 1px solid rgba(51, 65, 85, 0.5);
}

.page-btn {
  background: var(--color-bg, #0f172a);
  border: 1px solid var(--color-border, #334155);
  color: var(--color-text, #f8fafc);
  padding: 6px 14px;
  border-radius: 6px;
  font-size: 0.8125rem;
  cursor: pointer;
  transition: all 0.2s;
}

.page-btn:hover:not(:disabled) {
  background: var(--color-bg-hover, #334155);
  border-color: var(--color-primary, #38bdf8);
}

.page-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.page-indicator {
  font-size: 0.8125rem;
  color: var(--color-text-muted, #94a3b8);
}

/* Responsive */
@media (max-width: 768px) {
  .earnings-header {
    flex-direction: column;
  }

  .overview-metrics-grid {
    grid-template-columns: 1fr;
  }

  .presets-group {
    flex-direction: column;
    align-items: flex-start;
  }

  .tab-btn {
    padding: 12px 14px;
    font-size: 0.8125rem;
  }
}
</style>
