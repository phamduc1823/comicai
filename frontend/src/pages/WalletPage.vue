<script setup lang="ts">
import { transactionLabel, transactionDescription } from '@/utils/labels'
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useWalletStore } from '@/stores/wallet'
import { CoinPaymentService } from '@/services/coinPaymentService'
import { getErrorMessage } from '@/services/httpClient'
import PaymentPolicyModal from '@/components/wallet/PaymentPolicyModal.vue'
import BankQrPaymentModal from '@/components/wallet/BankQrPaymentModal.vue'
import type { TransactionType, TopUpPackage } from '@/types/wallet'
import { getCoinPaymentStatusLabel, type CoinPaymentOrder } from '@/types/payment'

const authStore = useAuthStore()
const walletStore = useWalletStore()

// State
const selectedType = ref<TransactionType | ''>('')
const currentPage = ref(1)
const isRateModalOpen = ref(false)

// Modals for Bank QR Payment
const isPolicyModalOpen = ref(false)
const isQrModalOpen = ref(false)
const isCreatingOrder = ref(false)
const activePaymentOrder = ref<CoinPaymentOrder | null>(null)
const orderCreationError = ref<string | null>(null)

// Payment Orders History (Lịch sử nạp Coin)
const paymentOrders = ref<CoinPaymentOrder[]>([])
const isLoadingOrders = ref(false)
const ordersError = ref<string | null>(null)
const ordersPage = ref(1)
const ordersPagination = ref<{ current_page: number; last_page: number; total: number; per_page: number } | null>(null)

// Fallback top-up packages if backend API is offline or loading
const defaultPackages: TopUpPackage[] = [
  { id: 'pkg_10', coins: 10, original_price: 10000, discount_percent: 0, final_price: 10000, badge: null },
  { id: 'pkg_20', coins: 20, original_price: 20000, discount_percent: 0, final_price: 20000, badge: null },
  { id: 'pkg_50', coins: 50, original_price: 50000, discount_percent: 0, final_price: 50000, badge: null },
  { id: 'pkg_100', coins: 100, original_price: 100000, discount_percent: 5, final_price: 95000, badge: 'Tiết kiệm 5%' },
  { id: 'pkg_200', coins: 200, original_price: 200000, discount_percent: 5, final_price: 190000, badge: 'Phổ biến nhất' },
  { id: 'pkg_500', coins: 500, original_price: 500000, discount_percent: 10, final_price: 450000, badge: 'Ưu đãi 10%' },
]

const availablePackages = computed<TopUpPackage[]>(() => {
  return walletStore.packages.length > 0 ? walletStore.packages : defaultPackages
})

const selectedPackageId = ref<string>('pkg_100')

const selectedPackage = computed<TopUpPackage>(() => {
  return (
    availablePackages.value.find((p) => p.id === selectedPackageId.value) ||
    availablePackages.value[3] ||
    availablePackages.value[0]
  )
})

const transactionTypes: { label: string; value: TransactionType | '' }[] = [
  { label: 'Tất cả', value: '' },
  { label: 'Nạp Coin QR', value: 'bank_transfer_topup' },
  { label: 'Mua VIP', value: 'comic_purchase' },
  { label: 'Hoàn Coin', value: 'refund' },
]

function handleRealtimeNotification(event: Event) {
  const customEv = event as CustomEvent
  const notif = customEv.detail?.notification
  if (notif?.type === 'coin_payment_approved') {
    walletStore.fetchWallet(true)
    loadPaymentOrders(ordersPage.value).then(() => {
      // Keep an open QR dialog in step with the approval
      const fresh = paymentOrders.value.find((o) => o.id === activePaymentOrder.value?.id)
      if (fresh) activePaymentOrder.value = fresh
    })
    loadTransactions(1)
  }
}

onMounted(async () => {
  if (typeof window !== 'undefined') {
    window.addEventListener('app:notification-received', handleRealtimeNotification)
  }

  if (authStore.isAuthenticated) {
    await Promise.all([
      walletStore.fetchWallet(true),
      loadTransactions(1),
      loadPaymentOrders(1),
    ])
  }
})

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('app:notification-received', handleRealtimeNotification)
  }
})

watch(selectedType, () => {
  currentPage.value = 1
  loadTransactions(1)
})

async function loadTransactions(page: number) {
  currentPage.value = page
  await walletStore.fetchTransactions(page, 15, selectedType.value || undefined)
}

async function loadPaymentOrders(page: number) {
  if (!authStore.isAuthenticated) return
  isLoadingOrders.value = true
  ordersError.value = null
  ordersPage.value = page

  try {
    const res = await CoinPaymentService.getUserOrders({ page, per_page: 10 })
    paymentOrders.value = res.data || []
    if (res.meta) {
      ordersPagination.value = res.meta
    }
  } catch (err) {
    ordersError.value = getErrorMessage(err, 'Không thể tải lịch sử đơn nạp Coin.')
  } finally {
    isLoadingOrders.value = false
  }
}

function handleSelectPackage(pkg: TopUpPackage) {
  selectedPackageId.value = pkg.id
  orderCreationError.value = null
}

function handleOpenPolicyModal() {
  orderCreationError.value = null
  isPolicyModalOpen.value = true
}

async function handlePolicyAgreed() {
  isCreatingOrder.value = true
  orderCreationError.value = null

  try {
    const res = await CoinPaymentService.createOrder(selectedPackage.value.id, true)
    activePaymentOrder.value = res.data
    isPolicyModalOpen.value = false
    isQrModalOpen.value = true
    await loadPaymentOrders(1)
  } catch (err) {
    orderCreationError.value = getErrorMessage(err, 'Không thể khởi tạo đơn nạp Coin. Vui lòng thử lại.')
    isPolicyModalOpen.value = false
  } finally {
    isCreatingOrder.value = false
  }
}

async function handleOrderUpdated(updated: CoinPaymentOrder) {
  activePaymentOrder.value = updated
  await Promise.all([
    walletStore.fetchWallet(true),
    loadPaymentOrders(ordersPage.value),
    loadTransactions(1),
  ])
}

function handleViewOrder(order: CoinPaymentOrder) {
  activePaymentOrder.value = order
  isQrModalOpen.value = true
}

function formatTransactionType(
  type: TransactionType,
  tx?: { reference_type?: string | null; description?: string }
): { label: string; isCredit: boolean } {
  switch (type) {
    case 'welcome_bonus':
      return { label: 'Thưởng chào mừng', isCredit: true }
    case 'comic_purchase':
      return { label: 'Mua truyện VIP', isCredit: false }
    case 'chapter_unlock':
      return { label: 'Mở khóa chương VIP', isCredit: false }
    case 'refund':
      return { label: 'Hoàn Coin', isCredit: true }
    case 'faucet':
      return { label: 'Coin thử nghiệm', isCredit: true }
    case 'top_up':
    case 'bank_transfer_topup':
      return { label: 'Nạp Coin QR', isCredit: true }
    case 'creator_revenue':
      return { label: 'Doanh thu sáng tác', isCredit: true }
    case 'creator_clawback':
      return { label: 'Thu hồi doanh thu', isCredit: false }
    case 'ai_usage_debit':
      return { label: tx?.reference_type === 'ai_post_request' ? 'AI hỗ trợ viết bài' : tx?.reference_type === 'ai_search' ? 'Tìm kiếm bằng AI' : 'Chat với AI', isCredit: false }
    case 'ai_usage_refund':
      // A refund references its debit, so the feature is named in the description.
      return { label: tx?.description?.includes('AI hỗ trợ viết bài') ? 'Hoàn Coin viết bài AI' : 'Hoàn Coin chat AI', isCredit: true }
    default:
      return { label: transactionLabel(type), isCredit: false }
  }
}

function formatVND(amount: number): string {
  return amount.toLocaleString('vi-VN') + 'đ'
}

function formatDate(dateStr: string): string {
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

function formatOrderStatus(status: string): { label: string; class: string } {
  return getCoinPaymentStatusLabel(status, false)
}
</script>

<template>
  <div class="wallet-page container">
    <header class="wallet-header">
      <div class="header-breadcrumb">
        <RouterLink to="/" class="breadcrumb-link">Trang chủ</RouterLink>
        <span class="breadcrumb-separator">/</span>
        <span class="breadcrumb-current">Ví Coin</span>
      </div>
      <h1 class="wallet-title">Quản lý Ví Coin & Nạp Coin</h1>
      <p class="wallet-subtitle">
        Sử dụng Coin để mua bản quyền đọc toàn bộ các chương truyện VIP vĩnh viễn trên BlueToon.
      </p>
    </header>

    <!-- Top Section: Balance Card & Quick Info -->
    <section class="wallet-summary-card" aria-label="Số dư ví hiện tại">
      <div class="summary-left">
        <div class="summary-icon-wrap" aria-hidden="true">
          <span class="summary-icon"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
        </div>
        <div class="summary-info">
          <span class="summary-label">Số dư Coin khả dụng</span>
          <div class="balance-display">
            <span class="balance-amount">{{ walletStore.formattedBalance }}</span>
            <span class="balance-currency">Coin</span>
          </div>
          <span class="summary-account">
            Tài khoản: <strong>{{ authStore.user?.email || authStore.user?.name }}</strong>
          </span>
        </div>
      </div>

      <div class="summary-right">
        <button
          type="button"
          class="btn-view-rate"
          @click="isRateModalOpen = true"
        >
          <span class="btn-icon" aria-hidden="true"><i class="fa-solid fa-circle-info" aria-hidden="true"></i></span>
          <span>Xem bảng quy đổi Coin</span>
        </button>
      </div>
    </section>

    <!-- Top-up Section: Fixed Packages & Bank QR Payment -->
    <section class="topup-section" aria-label="Khu vực Nạp Coin">
      <div class="topup-header">
        <div class="topup-title-wrap">
          <h2 class="topup-title">Nạp Coin vào Ví</h2>
          <span class="rate-badge">Tỷ lệ quy đổi: 1 Coin = 1.000 VNĐ</span>
        </div>
        <p class="topup-desc">
          Chọn một trong các gói nạp cố định bên dưới để nhận ưu đãi chiết khấu trực tiếp.
        </p>
      </div>

      <!-- Packages Grid -->
      <div class="packages-grid" role="radiogroup" aria-label="Danh sách gói nạp Coin">
        <div
          v-for="pkg in availablePackages"
          :key="pkg.id"
          class="package-card"
          :class="{
            'is-selected': selectedPackageId === pkg.id,
            'has-discount': pkg.discount_percent > 0,
          }"
          role="radio"
          :aria-checked="selectedPackageId === pkg.id"
          tabindex="0"
          @click="handleSelectPackage(pkg)"
          @keydown.enter.prevent="handleSelectPackage(pkg)"
          @keydown.space.prevent="handleSelectPackage(pkg)"
        >
          <!-- Badge if discounted or popular -->
          <span v-if="pkg.badge" class="package-badge">{{ pkg.badge }}</span>

          <div class="package-coin-row">
            <span class="coin-icon" aria-hidden="true"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
            <span class="coin-number">{{ pkg.coins }}</span>
            <span class="coin-unit">Coin</span>
          </div>

          <div class="package-price-row">
            <span v-if="pkg.discount_percent > 0" class="original-price">
              {{ formatVND(pkg.original_price) }}
            </span>
            <span class="final-price">
              {{ formatVND(pkg.final_price) }}
            </span>
          </div>

          <div class="package-action-indicator">
            <span class="select-indicator-dot"></span>
            <span class="select-label">{{ selectedPackageId === pkg.id ? 'Đã chọn' : 'Chọn gói' }}</span>
          </div>
        </div>
      </div>

      <!-- Bank QR Payment Method & Action Card (Replaced MoMo) -->
      <div class="bank-qr-payment-card">
        <div class="bank-qr-method-info">
          <div class="bank-qr-logo-box" aria-hidden="true">
            <span class="bank-qr-logo-icon"><i class="fa-solid fa-building-columns" aria-hidden="true"></i></span>
          </div>
          <div class="bank-qr-text-wrap">
            <h3 class="bank-qr-method-name">Chuyển khoản Ngân hàng qua QR</h3>
            <p class="bank-qr-method-desc">
              Quét mã VietQR chuyển khoản nhanh 24/7.
            </p>
          </div>
        </div>

        <div class="payment-checkout-summary">
          <div class="summary-line">
            <span class="line-label">Gói nạp:</span>
            <strong class="line-val">{{ selectedPackage.coins }} Coin</strong>
          </div>
          <div v-if="selectedPackage.discount_percent > 0" class="summary-line discount-line">
            <span class="line-label">Ưu đãi giảm giá:</span>
            <span class="line-val text-success">-{{ selectedPackage.discount_percent }}% (Tiết kiệm {{ formatVND(selectedPackage.original_price - selectedPackage.final_price) }})</span>
          </div>
          <div class="summary-line total-line">
            <span class="line-label">Tổng thanh toán:</span>
            <strong class="line-val total-price">{{ formatVND(selectedPackage.final_price) }}</strong>
          </div>

          <button
            type="button"
            class="btn-bank-qr-pay"
            @click="handleOpenPolicyModal"
          >
            <span>Xác nhận thanh toán qua QR chuyển khoản</span>
            <span class="btn-arrow" aria-hidden="true"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
          </button>
        </div>

        <!-- Payment Error Notice if any -->
        <div v-if="orderCreationError" class="payment-error-alert" role="alert">
          <span class="alert-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
          <span class="alert-text">{{ orderCreationError }}</span>
          <button
            type="button"
            class="alert-close-btn"
            aria-label="Đóng thông báo"
            @click="orderCreationError = null"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </div>
      </div>
    </section>

    <!-- Modal: Chính sách thanh toán (Bắt buộc xác nhận trước khi tạo QR) -->
    <PaymentPolicyModal
      :is-open="isPolicyModalOpen"
      :selected-package="selectedPackage"
      :is-loading="isCreatingOrder"
      @close="isPolicyModalOpen = false"
      @agree="handlePolicyAgreed"
    />

    <!-- Modal: Chi tiết & QR Thanh toán Đơn hàng -->
    <BankQrPaymentModal
      :is-open="isQrModalOpen"
      :order="activePaymentOrder"
      @close="isQrModalOpen = false"
      @updated="handleOrderUpdated"
    />

    <!-- Modal: Bảng quy đổi Coin -->
    <div
      v-if="isRateModalOpen"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="rate-modal-title"
      @click.self="isRateModalOpen = false"
    >
      <div class="modal-card">
        <div class="modal-header">
          <h3 id="rate-modal-title" class="modal-title">Bảng quy đổi Coin BlueToon</h3>
          <button
            type="button"
            class="modal-close-btn"
            aria-label="Đóng modal"
            @click="isRateModalOpen = false"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </div>

        <div class="modal-body">
          <div class="rate-highlight-box">
            <span class="rate-highlight-label">Tỷ lệ quy đổi tiêu chuẩn</span>
            <span class="rate-highlight-val">1 Coin = 1.000 VNĐ</span>
          </div>

          <p class="modal-desc">
            Coin là đơn vị tiền tệ nội bộ của BlueToon dùng để mở khóa bản quyền các bộ truyện VIP. Các gói nạp cố định và ưu đãi hiện hành:
          </p>

          <div class="rate-table-wrapper">
            <table class="rate-table">
              <thead>
                <tr>
                  <th scope="col">Gói nạp</th>
                  <th scope="col" class="text-right">Giá gốc</th>
                  <th scope="col" class="text-center">Ưu đãi</th>
                  <th scope="col" class="text-right">Giá thanh toán</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="pkg in availablePackages"
                  :key="'rate-' + pkg.id"
                  :class="{ 'highlight-row': pkg.id === selectedPackageId }"
                >
                  <td class="font-semibold"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ pkg.coins }} Coin</td>
                  <td class="text-right text-muted">{{ formatVND(pkg.original_price) }}</td>
                  <td class="text-center">
                    <span
                      class="discount-tag"
                      :class="{ 'has-deal': pkg.discount_percent > 0 }"
                    >
                      {{ pkg.discount_percent > 0 ? `-${pkg.discount_percent}%` : '0%' }}
                    </span>
                  </td>
                  <td class="text-right font-bold text-primary">{{ formatVND(pkg.final_price) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="modal-benefits-note">
            <p class="benefit-item">
              <span class="benefit-bullet" aria-hidden="true"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
              <span><strong>Sở hữu vĩnh viễn:</strong> Chỉ cần thanh toán Coin 1 lần để sở hữu toàn bộ các chương hiện tại và tất cả các chương mới phát hành sau này của truyện VIP.</span>
            </p>
            <p class="benefit-item">
              <span class="benefit-bullet" aria-hidden="true"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
              <span><strong>Ủng hộ tác giả:</strong> 70% doanh thu truyện VIP được phân phối trực tiếp đến ví của tác giả sáng tác.</span>
            </p>
          </div>
        </div>

        <div class="modal-footer">
          <button
            type="button"
            class="btn-modal-close"
            @click="isRateModalOpen = false"
          >
            Đã hiểu
          </button>
        </div>
      </div>
    </div>

    <!-- Payment Orders History Section (Lịch sử nạp Coin) -->
    <section class="payment-orders-section" aria-label="Lịch sử nạp Coin">
      <div class="section-header">
        <div class="title-with-badge">
          <h2 class="section-title">Lịch sử nạp Coin</h2>
          <span v-if="ordersPagination" class="count-badge">
            {{ ordersPagination.total }} đơn hàng
          </span>
        </div>
        <button
          type="button"
          class="btn-refresh-orders"
          title="Tải lại danh sách đơn nạp"
          :disabled="isLoadingOrders"
          @click="loadPaymentOrders(ordersPage)"
        >
          <span class="refresh-icon" :class="{ 'is-spinning': isLoadingOrders }"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i></span>
          <span>Làm mới</span>
        </button>
      </div>

      <!-- Loading State -->
      <div v-if="isLoadingOrders && paymentOrders.length === 0" class="transactions-loading" aria-busy="true">
        <div class="loading-spinner" aria-hidden="true"></div>
        <p>Đang tải danh sách đơn nạp Coin...</p>
      </div>

      <!-- Error State -->
      <div v-else-if="ordersError" class="transactions-error" role="alert">
        <span class="error-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <p>{{ ordersError }}</p>
        <button type="button" class="btn-retry" @click="loadPaymentOrders(ordersPage)">
          Thử lại
        </button>
      </div>

      <!-- Empty State -->
      <div v-else-if="paymentOrders.length === 0" class="transactions-empty">
        <span class="empty-icon" aria-hidden="true"><i class="fa-solid fa-credit-card" aria-hidden="true"></i></span>
        <h3 class="empty-title">Chưa có đơn nạp Coin nào</h3>
        <p class="empty-desc">
          Các đơn hàng nạp Coin qua chuyển khoản ngân hàng sẽ được lưu vết và hiển thị chi tiết tại đây.
        </p>
      </div>

      <!-- Orders Table -->
      <div v-else class="transactions-table-wrapper">
        <table class="transactions-table">
          <thead>
            <tr>
              <th scope="col">Mã giao dịch</th>
              <th scope="col">Gói nạp</th>
              <th scope="col" class="text-right">Số tiền</th>
              <th scope="col">Thời gian tạo</th>
              <th scope="col" class="text-center">Trạng thái</th>
              <th scope="col" class="text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="order in paymentOrders" :key="'order-' + order.id">
              <td class="col-order-code">
                <strong class="order-code-badge font-mono">#{{ order.order_code }}</strong>
              </td>
              <td class="col-package">
                <span class="package-coins-text"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ order.coin_amount }} Coin</span>
              </td>
              <td class="col-amount text-right">
                <strong class="order-amount-text">{{ formatVND(order.payment_amount) }}</strong>
              </td>
              <td class="col-time">{{ formatDate(order.created_at) }}</td>
              <td class="col-status text-center">
                <span class="order-status-tag" :class="formatOrderStatus(order.status).class">
                  {{ formatOrderStatus(order.status).label }}
                </span>
              </td>
              <td class="col-actions text-right">
                <button
                  type="button"
                  class="btn-view-order"
                  @click="handleViewOrder(order)"
                >
                  <span>{{ order.status === 'pending' ? 'Xem mã QR' : 'Chi tiết' }}</span>
                </button>
              </td>
            </tr>
          </tbody>
        </table>

        <!-- Orders Pagination -->
        <nav
          v-if="ordersPagination && ordersPagination.last_page > 1"
          class="pagination-bar"
          aria-label="Phân trang lịch sử đơn nạp Coin"
        >
          <button
            type="button"
            class="btn-page"
            :disabled="ordersPage <= 1 || isLoadingOrders"
            @click="loadPaymentOrders(ordersPage - 1)"
          >
            ‹ Trang trước
          </button>
          <span class="page-info">
            Trang {{ ordersPage }} / {{ ordersPagination.last_page }}
          </span>
          <button
            type="button"
            class="btn-page"
            :disabled="ordersPage >= ordersPagination.last_page || isLoadingOrders"
            @click="loadPaymentOrders(ordersPage + 1)"
          >
            Trang sau ›
          </button>
        </nav>
      </div>
    </section>

    <!-- Transaction History Section -->
    <section class="transactions-section" aria-label="Lịch sử giao dịch ví Coin">
      <div class="section-header">
        <div class="title-with-badge">
          <h2 class="section-title">Lịch sử giao dịch</h2>
          <span v-if="walletStore.pagination" class="count-badge">
            {{ walletStore.pagination.total }} giao dịch
          </span>
        </div>

        <!-- Filter Tabs -->
        <div class="type-filters" role="tablist" aria-label="Lọc theo loại giao dịch">
          <button
            v-for="tab in transactionTypes"
            :key="tab.value"
            type="button"
            class="filter-tab"
            :class="{ 'is-active': selectedType === tab.value }"
            role="tab"
            :aria-selected="selectedType === tab.value"
            @click="selectedType = tab.value"
          >
            {{ tab.label }}
          </button>
        </div>
      </div>

      <!-- Loading State -->
      <div v-if="walletStore.isLoadingTransactions" class="transactions-loading" aria-busy="true">
        <div class="loading-spinner" aria-hidden="true"></div>
        <p>Đang tải danh sách giao dịch...</p>
      </div>

      <!-- Error State -->
      <div v-else-if="walletStore.transactionsError" class="transactions-error" role="alert">
        <span class="error-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <p>{{ walletStore.transactionsError }}</p>
        <button type="button" class="btn-retry" @click="loadTransactions(currentPage)">
          Thử lại
        </button>
      </div>

      <!-- Empty State -->
      <div v-else-if="walletStore.transactions.length === 0" class="transactions-empty">
        <span class="empty-icon" aria-hidden="true"><i class="fa-solid fa-inbox" aria-hidden="true"></i></span>
        <h3 class="empty-title">Chưa có giao dịch nào</h3>
        <p class="empty-desc">
          {{ selectedType ? 'Không tìm thấy giao dịch thuộc loại này.' : 'Các biến động số dư Coin (thưởng, mở khóa VIP, hoàn tiền) sẽ xuất hiện tại đây.' }}
        </p>
      </div>

      <!-- Transactions Table -->
      <div v-else class="transactions-table-wrapper">
        <table class="transactions-table">
          <thead>
            <tr>
              <th scope="col">Thời gian</th>
              <th scope="col">Loại giao dịch</th>
              <th scope="col" class="text-right">Biến động</th>
              <th scope="col" class="text-right">Số dư sau</th>
              <th scope="col">Mô tả</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="tx in walletStore.transactions" :key="tx.id">
              <td class="col-time">{{ formatDate(tx.created_at) }}</td>
              <td class="col-type">
                <span
                  class="tx-type-tag"
                  :class="'type-' + tx.type"
                >
                  {{ formatTransactionType(tx.type, tx).label }}
                </span>
              </td>
              <td class="col-amount text-right">
                <span
                  class="amount-value"
                  :class="formatTransactionType(tx.type, tx).isCredit ? 'amount-credit' : 'amount-debit'"
                >
                  {{ formatTransactionType(tx.type, tx).isCredit ? '+' : '-' }}{{ tx.amount }} Coin
                </span>
              </td>
              <td class="col-balance text-right">
                <span class="balance-after">{{ tx.balance_after }} Coin</span>
              </td>
              <td class="col-desc">
                <span class="desc-text" :title="tx.description">{{ transactionDescription(tx.description) }}</span>
              </td>
            </tr>
          </tbody>
        </table>

        <!-- Pagination Bar -->
        <nav
          v-if="walletStore.pagination && walletStore.pagination.last_page > 1"
          class="pagination-bar"
          aria-label="Phân trang lịch sử giao dịch"
        >
          <button
            type="button"
            class="btn-page"
            :disabled="currentPage <= 1 || walletStore.isLoadingTransactions"
            @click="loadTransactions(currentPage - 1)"
          >
            ‹ Trang trước
          </button>
          <span class="page-info">
            Trang {{ currentPage }} / {{ walletStore.pagination.last_page }}
          </span>
          <button
            type="button"
            class="btn-page"
            :disabled="currentPage >= walletStore.pagination.last_page || walletStore.isLoadingTransactions"
            @click="loadTransactions(currentPage + 1)"
          >
            Trang sau ›
          </button>
        </nav>
      </div>
    </section>
  </div>
</template>

<style scoped>
.wallet-page {
  padding-top: var(--spacing-xl);
  padding-bottom: var(--spacing-3xl);
  min-height: 80vh;
}

.wallet-header {
  margin-bottom: var(--spacing-xl);
}

.header-breadcrumb {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  font-size: var(--font-size-sm);
  color: var(--color-text-muted);
  margin-bottom: var(--spacing-xs);
}

.breadcrumb-link {
  color: var(--color-text-muted);
  text-decoration: none;
  transition: color 0.15s ease;
}

.breadcrumb-link:hover {
  color: var(--color-primary);
}

.breadcrumb-separator {
  color: var(--color-border);
}

.breadcrumb-current {
  color: var(--color-text);
  font-weight: 500;
}

.wallet-title {
  font-size: var(--font-size-2xl);
  font-weight: 700;
  color: var(--color-text);
  margin: 0 0 var(--spacing-xs) 0;
}

.wallet-subtitle {
  color: var(--color-text-muted);
  font-size: var(--font-size-base);
  margin: 0;
}

/* Balance Summary Card */
.wallet-summary-card {
  background: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-xl);
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-lg);
  margin-bottom: var(--spacing-2xl);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.04);
}

.summary-left {
  display: flex;
  align-items: center;
  gap: var(--spacing-lg);
}

.summary-icon-wrap {
  width: 56px;
  height: 56px;
  border-radius: var(--radius-md);
  background: rgba(245, 158, 11, 0.12);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 28px;
  flex-shrink: 0;
}

.summary-info {
  display: flex;
  flex-direction: column;
}

.summary-label {
  font-size: var(--font-size-sm);
  color: var(--color-text-muted);
  font-weight: 500;
}

.balance-display {
  display: flex;
  align-items: baseline;
  gap: var(--spacing-xs);
  margin: 2px 0;
}

.balance-amount {
  font-size: 2rem;
  font-weight: 800;
  color: #f59e0b;
  line-height: 1.1;
}

.balance-currency {
  font-size: var(--font-size-base);
  font-weight: 600;
  color: var(--color-text-muted);
}

.summary-account {
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
}

.summary-account strong {
  color: var(--color-text);
}

.btn-view-rate {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 16px;
  border: 1px solid var(--color-border);
  background: var(--color-bg);
  color: var(--color-text);
  border-radius: var(--radius-md);
  font-size: var(--font-size-sm);
  font-weight: 500;
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-view-rate:hover {
  border-color: var(--color-primary);
  color: var(--color-primary);
  background: rgba(99, 102, 241, 0.06);
}

/* Top-up Section */
.topup-section {
  background: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-xl);
  margin-bottom: var(--spacing-2xl);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.04);
}

.topup-header {
  margin-bottom: var(--spacing-lg);
}

.topup-title-wrap {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  flex-wrap: wrap;
  margin-bottom: var(--spacing-xs);
}

.topup-title {
  font-size: var(--font-size-xl);
  font-weight: 700;
  color: var(--color-text);
  margin: 0;
}

.rate-badge {
  font-size: var(--font-size-xs);
  font-weight: 600;
  color: #4f46e5;
  background: rgba(79, 70, 229, 0.1);
  padding: 3px 10px;
  border-radius: 999px;
}

.topup-desc {
  color: var(--color-text-muted);
  font-size: var(--font-size-sm);
  margin: 0;
}

/* Packages Grid */
.packages-grid {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: var(--spacing-md);
  margin-bottom: var(--spacing-xl);
}

@media (min-width: 640px) {
  .packages-grid {
    grid-template-columns: repeat(3, 1fr);
  }
}

@media (min-width: 1024px) {
  .packages-grid {
    grid-template-columns: repeat(6, 1fr);
  }
}

.package-card {
  position: relative;
  background: var(--color-bg);
  border: 2px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  cursor: pointer;
  border: 1px solid var(--color-border);
  transition: all 0.2s ease;
  user-select: none;
}

.package-card:hover {
  border-color: #38bdf8;
  transform: translateY(-2px);
  box-shadow: 0 0 0 1px rgba(56, 189, 248, 0.2), 0 4px 12px rgba(0, 0, 0, 0.06);
}

.package-card.is-selected {
  border-color: #0284c7;
  background: rgba(14, 165, 233, 0.08);
  box-shadow: 0 0 0 2px rgba(14, 165, 233, 0.2);
}

.package-card:focus-visible {
  outline: none;
  box-shadow: 0 0 0 3px rgba(14, 165, 233, 0.25);
}

.package-badge {
  position: absolute;
  top: -9px;
  right: 8px;
  background: linear-gradient(135deg, #0284c7, #38bdf8);
  color: #ffffff;
  font-size: 10px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 999px;
  box-shadow: 0 2px 4px rgba(14, 165, 233, 0.3);
}

.package-coin-row {
  display: flex;
  align-items: baseline;
  gap: 4px;
  margin: var(--spacing-xs) 0;
}

.package-coin-row .coin-icon {
  font-size: 18px;
}

.package-coin-row .coin-number {
  font-size: 1.4rem;
  font-weight: 800;
  color: #f59e0b;
}

.package-coin-row .coin-unit {
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
  font-weight: 600;
}

.package-price-row {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
  min-height: 42px;
  justify-content: center;
  margin-bottom: var(--spacing-xs);
}

.original-price {
  font-size: 11px;
  color: var(--color-text-muted);
  text-decoration: line-through;
}

.final-price {
  font-size: var(--font-size-sm);
  font-weight: 700;
  color: var(--color-text);
}

.package-action-indicator {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 11px;
  font-weight: 600;
  color: var(--color-text-muted);
  margin-top: auto;
}

.select-indicator-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  border: 1px solid var(--color-border);
  background: var(--color-bg-surface);
  transition: all 0.15s ease;
}

.package-card.is-selected .select-indicator-dot {
  background: #0284c7;
  border-color: #0284c7;
  box-shadow: 0 0 6px rgba(14, 165, 233, 0.5);
}

.package-card.is-selected .select-label {
  color: #0284c7;
  font-weight: 700;
}

/* Bank QR Payment Method Card */
.bank-qr-payment-card {
  background: var(--color-bg);
  border: 1px solid rgba(56, 189, 248, 0.25);
  border-radius: var(--radius-md);
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.bank-qr-method-info {
  display: flex;
  align-items: center;
  gap: var(--spacing-md);
}

.bank-qr-logo-box {
  width: 48px;
  height: 48px;
  border-radius: var(--radius-md);
  background: rgba(56, 189, 248, 0.15);
  border: 1px solid rgba(56, 189, 248, 0.3);
  color: #38bdf8;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 24px;
  flex-shrink: 0;
}

.bank-qr-text-wrap {
  display: flex;
  flex-direction: column;
}

.bank-qr-method-name {
  font-size: var(--font-size-base);
  font-weight: 700;
  color: var(--color-text);
  margin: 0 0 2px 0;
}

.bank-qr-method-desc {
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
  margin: 0;
}

.payment-checkout-summary {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-top: var(--spacing-md);
  border-top: 1px dashed var(--color-border);
}

.summary-line {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: var(--font-size-sm);
}

.summary-line .line-label {
  color: var(--color-text-muted);
}

.summary-line .line-val {
  color: var(--color-text);
}

.discount-line .line-val {
  font-size: var(--font-size-xs);
  font-weight: 600;
}

.total-line {
  padding-top: 6px;
  border-top: 1px solid var(--color-border);
  font-size: var(--font-size-base);
}

.total-price {
  font-size: 1.25rem;
  color: #38bdf8;
  font-weight: 800;
}

.btn-bank-qr-pay {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  margin-top: 8px;
  padding: 12px 24px;
  background: linear-gradient(135deg, #0284c7 0%, #38bdf8 100%);
  color: #0f172a;
  border: none;
  border-radius: var(--radius-md);
  font-size: var(--font-size-base);
  font-weight: 700;
  cursor: pointer;
  transition: all 0.2s ease;
  box-shadow: 0 4px 14px rgba(56, 189, 248, 0.3);
}

.btn-bank-qr-pay:hover {
  transform: translateY(-1px);
  box-shadow: 0 6px 18px rgba(56, 189, 248, 0.45);
}

.btn-arrow {
  transition: transform 0.2s ease;
}

.btn-bank-qr-pay:hover .btn-arrow {
  transform: translateX(3px);
}

/* Payment Error Notice */
.payment-error-alert {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  background: rgba(239, 68, 68, 0.1);
  border: 1px solid rgba(239, 68, 68, 0.25);
  border-radius: var(--radius-md);
  font-size: var(--font-size-sm);
  color: #fca5a5;
}

/* Payment Orders Section Styles */
.payment-orders-section {
  margin-top: var(--spacing-2xl);
  margin-bottom: var(--spacing-2xl);
}

.btn-refresh-orders {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  background: var(--color-bg-surface);
  color: var(--color-text-muted);
  font-size: var(--font-size-xs);
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-refresh-orders:hover:not(:disabled) {
  color: #38bdf8;
  border-color: #38bdf8;
  background: rgba(56, 189, 248, 0.05);
}

.refresh-icon.is-spinning {
  display: inline-block;
  animation: spin 0.8s linear infinite;
}

.order-code-badge {
  font-family: monospace;
  font-size: 13px;
  color: #38bdf8;
}

.package-coins-text {
  font-weight: 600;
  color: #f1f5f9;
}

.order-amount-text {
  color: #38bdf8;
}

.order-status-tag {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 9999px;
  font-size: 11px;
  font-weight: 600;
}

.order-status-tag.status-pending {
  background: rgba(245, 158, 11, 0.15);
  color: #fbbf24;
  border: 1px solid rgba(245, 158, 11, 0.3);
}

.order-status-tag.status-processing,
.order-status-tag.status-awaiting {
  background: rgba(14, 165, 233, 0.15);
  color: #38bdf8;
  border: 1px solid rgba(14, 165, 233, 0.3);
}

.order-status-tag.status-paid {
  background: rgba(16, 185, 129, 0.15);
  color: #34d399;
  border: 1px solid rgba(16, 185, 129, 0.3);
}

.order-status-tag.status-expired {
  background: rgba(100, 116, 139, 0.2);
  color: #94a3b8;
  border: 1px solid rgba(100, 116, 139, 0.3);
}

.order-status-tag.status-cancelled {
  background: rgba(239, 68, 68, 0.15);
  color: #f87171;
  border: 1px solid rgba(239, 68, 68, 0.3);
}

.order-status-tag.status-rejected {
  background: rgba(239, 68, 68, 0.2);
  color: #fca5a5;
  border: 1px solid rgba(239, 68, 68, 0.4);
}

.btn-view-order {
  padding: 5px 12px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(56, 189, 248, 0.3);
  background: rgba(56, 189, 248, 0.1);
  color: #38bdf8;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-view-order:hover {
  background: rgba(56, 189, 248, 0.2);
  color: #ffffff;
  border-color: #38bdf8;
}

/* Modal: Rate explanation */
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.5);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1000;
  padding: var(--spacing-md);
}

.modal-card {
  background: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  max-width: 540px;
  width: 100%;
  box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2);
  display: flex;
  flex-direction: column;
}

.modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-lg);
  border-bottom: 1px solid var(--color-border);
}

.modal-title {
  margin: 0;
  font-size: var(--font-size-lg);
  font-weight: 700;
  color: var(--color-text);
}

.modal-close-btn {
  background: transparent;
  border: none;
  font-size: 18px;
  color: var(--color-text-muted);
  cursor: pointer;
}

.modal-close-btn:hover {
  color: var(--color-text);
}

.modal-body {
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.rate-highlight-box {
  background: rgba(245, 158, 11, 0.08);
  border: 1px solid rgba(245, 158, 11, 0.3);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.rate-highlight-label {
  font-size: var(--font-size-sm);
  color: var(--color-text-muted);
}

.rate-highlight-val {
  font-size: var(--font-size-lg);
  font-weight: 800;
  color: #f59e0b;
}

.modal-desc {
  font-size: var(--font-size-sm);
  color: var(--color-text-muted);
  margin: 0;
  line-height: 1.5;
}

.rate-table-wrapper {
  overflow-x: auto;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
}

.rate-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-sm);
}

.rate-table th {
  background: var(--color-bg);
  padding: 8px 12px;
  font-weight: 600;
  color: var(--color-text-muted);
  border-bottom: 1px solid var(--color-border);
}

.rate-table td {
  padding: 8px 12px;
  border-bottom: 1px solid var(--color-border);
  color: var(--color-text);
}

.rate-table tr:last-child td {
  border-bottom: none;
}

.highlight-row {
  background: rgba(14, 165, 233, 0.08);
}

.discount-tag {
  display: inline-block;
  padding: 2px 6px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 700;
  color: var(--color-text-muted);
  background: var(--color-bg);
}

.discount-tag.has-deal {
  color: #16a34a;
  background: rgba(22, 163, 74, 0.1);
}

.modal-benefits-note {
  display: flex;
  flex-direction: column;
  gap: 8px;
  background: var(--color-bg);
  padding: var(--spacing-md);
  border-radius: var(--radius-md);
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
  line-height: 1.5;
}

.benefit-item {
  display: flex;
  gap: 8px;
  margin: 0;
}

.benefit-bullet {
  color: #16a34a;
  font-weight: 700;
}

.modal-footer {
  padding: var(--spacing-md) var(--spacing-lg);
  border-top: 1px solid var(--color-border);
  display: flex;
  justify-content: flex-end;
}

.btn-modal-close {
  padding: 8px 20px;
  background: var(--color-primary);
  color: #ffffff;
  border: none;
  border-radius: var(--radius-md);
  font-weight: 600;
  cursor: pointer;
}

/* Transactions History Section */
.transactions-section {
  background: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-xl);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.04);
}

.section-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-md);
  margin-bottom: var(--spacing-lg);
  padding-bottom: var(--spacing-md);
  border-bottom: 1px solid var(--color-border);
}

.title-with-badge {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
}

.section-title {
  font-size: var(--font-size-lg);
  font-weight: 700;
  color: var(--color-text);
  margin: 0;
}

.count-badge {
  font-size: var(--font-size-xs);
  padding: 2px 8px;
  background: var(--color-bg);
  border: 1px solid var(--color-border);
  border-radius: 999px;
  color: var(--color-text-muted);
  font-weight: 500;
}

.type-filters {
  display: flex;
  gap: 4px;
  flex-wrap: wrap;
}

.filter-tab {
  padding: 6px 12px;
  border-radius: var(--radius-md);
  border: 1px solid transparent;
  background: transparent;
  color: var(--color-text-muted);
  font-size: var(--font-size-sm);
  font-weight: 500;
  cursor: pointer;
  transition: all 0.15s ease;
}

.filter-tab:hover {
  background: var(--color-bg);
  color: var(--color-text);
}

.filter-tab.is-active {
  background: var(--color-bg);
  border-color: var(--color-border);
  color: var(--color-primary);
  font-weight: 600;
}

.transactions-loading,
.transactions-empty,
.transactions-error {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-3xl) var(--spacing-md);
  text-align: center;
  color: var(--color-text-muted);
}

.empty-icon,
.error-icon {
  font-size: 36px;
  margin-bottom: var(--spacing-xs);
}

.empty-title {
  font-size: var(--font-size-base);
  font-weight: 600;
  color: var(--color-text);
  margin: 0 0 4px 0;
}

.empty-desc {
  font-size: var(--font-size-sm);
  margin: 0;
  max-width: 420px;
}

.transactions-table-wrapper {
  overflow-x: auto;
}

.transactions-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-sm);
}

.transactions-table th {
  text-align: left;
  padding: 10px 14px;
  color: var(--color-text-muted);
  font-weight: 600;
  border-bottom: 1px solid var(--color-border);
  white-space: nowrap;
}

.transactions-table td {
  padding: 12px 14px;
  border-bottom: 1px solid var(--color-border);
  vertical-align: middle;
}

.transactions-table tbody tr:hover {
  background: rgba(0, 0, 0, 0.015);
}

.col-time {
  white-space: nowrap;
  color: var(--color-text-muted);
  font-size: var(--font-size-xs);
}

.tx-type-tag {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
}

.type-welcome_bonus {
  background: rgba(22, 163, 74, 0.1);
  color: #16a34a;
}

.type-comic_purchase,
.type-chapter_unlock {
  background: rgba(79, 70, 229, 0.1);
  color: #4f46e5;
}

.type-refund {
  background: rgba(14, 165, 233, 0.1);
  color: #0284c7;
}

.type-faucet {
  background: rgba(245, 158, 11, 0.1);
  color: #d97706;
}

.type-creator_revenue,
.type-top_up {
  background: rgba(16, 185, 129, 0.1);
  color: #059669;
}

.type-creator_clawback {
  background: rgba(239, 68, 68, 0.1);
  color: #dc2626;
}

.amount-value {
  font-weight: 700;
  font-size: var(--font-size-sm);
}

.amount-credit {
  color: #16a34a;
}

.amount-debit {
  color: #dc2626;
}

.balance-after {
  font-weight: 600;
  color: var(--color-text);
}

.col-desc {
  max-width: 320px;
}

.desc-text {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  color: var(--color-text-muted);
  line-height: 1.4;
}

.pagination-bar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--spacing-md);
  margin-top: var(--spacing-lg);
  padding-top: var(--spacing-md);
  border-top: 1px solid var(--color-border);
}

.btn-page {
  padding: 6px 14px;
  background: var(--color-bg);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  font-size: var(--font-size-xs);
  font-weight: 500;
  color: var(--color-text);
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-page:hover:not(:disabled) {
  border-color: var(--color-primary);
  color: var(--color-primary);
}

.btn-page:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.page-info {
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
}

.text-right {
  text-align: right;
}

.text-center {
  text-align: center;
}

.font-semibold {
  font-weight: 600;
}

.font-bold {
  font-weight: 700;
}

.text-muted {
  color: var(--color-text-muted);
}

.text-primary {
  color: var(--color-primary);
}

.text-success {
  color: #16a34a;
}
</style>
