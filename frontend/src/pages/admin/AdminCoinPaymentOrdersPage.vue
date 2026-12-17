<script setup lang="ts">
import { auditActionLabel } from '@/utils/labels'
import { ref, onMounted, onUnmounted } from 'vue'
import AdminLayout from '@/layouts/AdminLayout.vue'
import { CoinPaymentService } from '@/services/coinPaymentService'
import {
  type CoinPaymentOrder,
  type CoinPaymentStats,
  isPaymentOrderExpired,
  canAdminActOnOrder,
} from '@/types/payment'
import { getErrorMessage } from '@/services/httpClient'
import { getEcho } from '@/services/echoService'

// State
const orders = ref<CoinPaymentOrder[]>([])
const stats = ref<CoinPaymentStats | null>(null)
const isLoading = ref(false)
const errorMessage = ref<string | null>(null)
const successMessage = ref<string | null>(null)

// Filters & Pagination
const searchQuery = ref('')
const statusFilter = ref('all')
const startDate = ref('')
const endDate = ref('')
const currentPage = ref(1)
const totalPages = ref(1)
const totalItems = ref(0)
const perPage = ref(20)

// Detail & Action Modal State
const selectedOrder = ref<CoinPaymentOrder | null>(null)
const isDetailModalOpen = ref(false)
const isConfirmModalOpen = ref(false)
const isRejectModalOpen = ref(false)
const isSubmittingAction = ref(false)

// Action form fields
const bankReferenceInput = ref('')
const adminNoteInput = ref('')
const rejectReasonInput = ref('')
const modalErrorMessage = ref<string | null>(null)

// Copy feedback state
const copiedField = ref<string | null>(null)
let copyTimeout: ReturnType<typeof setTimeout> | null = null

async function copyText(text: string, field: string) {
  try {
    await navigator.clipboard.writeText(text)
    copiedField.value = field
    if (copyTimeout) clearTimeout(copyTimeout)
    copyTimeout = setTimeout(() => {
      copiedField.value = null
    }, 2000)
  } catch {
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

function handleNotificationEvent(event: Event) {
  const customEv = event as CustomEvent
  const notifType = customEv.detail?.notification?.type
  if (notifType === 'coin_payment_submitted' || notifType === 'coin_payment_approved') {
    fetchStats()
    fetchOrders()
  }
}

onMounted(async () => {
  if (typeof window !== 'undefined') {
    window.addEventListener('app:notification-received', handleNotificationEvent)
  }

  const echo = getEcho()
  if (echo) {
    try {
      echo.private('admin.coin-payments')
        .listen('.CoinPaymentSubmitted', () => {
          fetchStats()
          fetchOrders()
        })
    } catch {
      // Graceful fallback to window event and refresh
    }
  }

  await Promise.all([
    fetchStats(),
    fetchOrders(),
  ])
})

onUnmounted(() => {
  if (copyTimeout) clearTimeout(copyTimeout)
  if (typeof window !== 'undefined') {
    window.removeEventListener('app:notification-received', handleNotificationEvent)
  }
  const echo = getEcho()
  if (echo) {
    try {
      echo.leave('admin.coin-payments')
    } catch {
      // No-op
    }
  }
})

async function fetchStats() {
  try {
    const res = await CoinPaymentService.getAdminStats()
    stats.value = res.data
  } catch (err) {
    console.error('Failed to load stats:', err)
  }
}

async function fetchOrders() {
  isLoading.value = true
  errorMessage.value = null

  try {
    const res = await CoinPaymentService.getAdminOrders({
      q: searchQuery.value.trim() || undefined,
      status: statusFilter.value !== 'all' ? statusFilter.value : undefined,
      start_date: startDate.value || undefined,
      end_date: endDate.value || undefined,
      page: currentPage.value,
      per_page: perPage.value,
    })

    orders.value = res.data || []
    if (res.meta) {
      totalPages.value = res.meta.last_page
      totalItems.value = res.meta.total
    }
  } catch (err) {
    errorMessage.value = getErrorMessage(err, 'Không thể tải danh sách đơn nạp Coin.')
  } finally {
    isLoading.value = false
  }
}

function handleSearch() {
  currentPage.value = 1
  fetchOrders()
}

function handleResetFilters() {
  searchQuery.value = ''
  statusFilter.value = 'all'
  startDate.value = ''
  endDate.value = ''
  currentPage.value = 1
  fetchOrders()
}

function handlePageChange(page: number) {
  if (page < 1 || page > totalPages.value) return
  currentPage.value = page
  fetchOrders()
}

async function handleViewDetail(order: CoinPaymentOrder) {
  modalErrorMessage.value = null
  try {
    const res = await CoinPaymentService.getAdminOrder(order.id)
    selectedOrder.value = res.data
  } catch {
    selectedOrder.value = order
  }
  isDetailModalOpen.value = true
}

function openConfirmModal(order: CoinPaymentOrder) {
  if (!canAct(order)) {
    alert('Đơn nạp Coin này đã hết hạn hoặc không ở trạng thái cho phép duyệt.')
    return
  }
  selectedOrder.value = order
  bankReferenceInput.value = order.bank_reference || ''
  adminNoteInput.value = ''
  modalErrorMessage.value = null
  isConfirmModalOpen.value = true
}

function openRejectModal(order: CoinPaymentOrder) {
  if (!canAct(order)) {
    alert('Đơn nạp Coin này đã hết hạn hoặc không ở trạng thái cho phép từ chối.')
    return
  }
  selectedOrder.value = order
  rejectReasonInput.value = ''
  modalErrorMessage.value = null
  isRejectModalOpen.value = true
}

async function executeConfirm() {
  if (!selectedOrder.value) return
  isSubmittingAction.value = true
  modalErrorMessage.value = null
  successMessage.value = null

  try {
    const res = await CoinPaymentService.confirmOrder(selectedOrder.value.id, {
      bank_reference: bankReferenceInput.value.trim() || undefined,
      note: adminNoteInput.value.trim() || undefined,
    })

    successMessage.value = `Xác nhận thành công đơn #${res.data.order_code}! Đã cộng ${res.data.coin_amount} Coin cho tài khoản.`
    isConfirmModalOpen.value = false
    isDetailModalOpen.value = false
    await Promise.all([fetchStats(), fetchOrders()])
  } catch (err) {
    modalErrorMessage.value = getErrorMessage(err, 'Không thể xác nhận giao dịch.')
  } finally {
    isSubmittingAction.value = false
  }
}

async function executeReject() {
  if (!selectedOrder.value) return
  if (!rejectReasonInput.value.trim()) {
    modalErrorMessage.value = 'Vui lòng nhập lý do từ chối giao dịch.'
    return
  }

  isSubmittingAction.value = true
  modalErrorMessage.value = null
  successMessage.value = null

  try {
    const res = await CoinPaymentService.rejectOrder(selectedOrder.value.id, {
      reason: rejectReasonInput.value.trim(),
    })

    successMessage.value = `Đã từ chối đơn #${res.data.order_code}.`
    isRejectModalOpen.value = false
    isDetailModalOpen.value = false
    await Promise.all([fetchStats(), fetchOrders()])
  } catch (err) {
    modalErrorMessage.value = getErrorMessage(err, 'Không thể từ chối giao dịch.')
  } finally {
    isSubmittingAction.value = false
  }
}

function formatVND(amount: number): string {
  return amount.toLocaleString('vi-VN') + ' VNĐ'
}

function formatDate(dateStr: string | null): string {
  if (!dateStr) return '—'
  return new Date(dateStr).toLocaleString('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function canAct(order: CoinPaymentOrder): boolean {
  return canAdminActOnOrder(order)
}

function formatStatus(orderOrStatus: CoinPaymentOrder | string): { label: string; class: string } {
  if (typeof orderOrStatus === 'object') {
    if (isPaymentOrderExpired(orderOrStatus)) {
      return { label: 'Đã hết hạn', class: 'status-expired' }
    }
    return formatStatus(orderOrStatus.status)
  }

  switch (orderOrStatus) {
    case 'pending':
      return { label: 'Chờ chuyển khoản', class: 'status-pending' }
    case 'awaiting_verification':
      return { label: 'Đang xử lý', class: 'status-awaiting' }
    case 'paid':
      return { label: 'Đã thanh toán', class: 'status-paid' }
    case 'expired':
      return { label: 'Đã hết hạn', class: 'status-expired' }
    case 'cancelled':
      return { label: 'Đã hủy', class: 'status-cancelled' }
    case 'rejected':
      return { label: 'Bị từ chối', class: 'status-rejected' }
    default:
      return { label: orderOrStatus, class: '' }
  }
}
</script>

<template>
  <AdminLayout>
    <div class="admin-payment-page">
      <!-- Page Header -->
      <header class="page-header">
        <div class="header-left">
          <h1 class="page-title">Quản lý Đơn nạp Coin</h1>
          <p class="page-desc">
            Theo dõi, đối chiếu số dư tài khoản ngân hàng thực tế và xác nhận cộng Coin cho người đọc.
          </p>
        </div>
        <div class="header-actions">
          <button
            type="button"
            class="btn-refresh"
            :disabled="isLoading"
            @click="fetchOrders"
          >
            <span class="refresh-icon" :class="{ 'is-spinning': isLoading }"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i></span>
            <span>Tải lại</span>
          </button>
        </div>
      </header>

      <!-- Feedback Success Message -->
      <div v-if="successMessage" class="alert-box alert-success" role="status">
        <span class="alert-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
        <span>{{ successMessage }}</span>
        <button type="button" class="btn-close-alert" @click="successMessage = null"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>

      <!-- Feedback Error Message -->
      <div v-if="errorMessage" class="alert-box alert-error" role="alert">
        <span class="alert-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span>{{ errorMessage }}</span>
        <button type="button" class="btn-close-alert" @click="errorMessage = null"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>

      <!-- Section 11.1: Dashboard Statistics -->
      <section v-if="stats" class="stats-grid" aria-label="Thống kê đơn nạp Coin">
        <div class="stat-card">
          <span class="stat-label">Đơn hôm nay</span>
          <strong class="stat-val text-primary">{{ stats.today_orders_count }}</strong>
          <span class="stat-sub">Đơn khởi tạo</span>
        </div>

        <div class="stat-card">
          <span class="stat-label">Chờ xác minh</span>
          <strong class="stat-val text-warning">{{ stats.awaiting_verification_count }}</strong>
          <span class="stat-sub">Đã bấm chuyển khoản</span>
        </div>

        <div class="stat-card">
          <span class="stat-label">Chờ thanh toán</span>
          <strong class="stat-val text-muted">{{ stats.pending_count }}</strong>
          <span class="stat-sub">Trong thời hạn</span>
        </div>

        <div class="stat-card">
          <span class="stat-label">Đã xác nhận</span>
          <strong class="stat-val text-success">{{ stats.paid_count }}</strong>
          <span class="stat-sub">Thành công</span>
        </div>

        <div class="stat-card">
          <span class="stat-label">Tổng tiền đã nhận</span>
          <strong class="stat-val text-accent">{{ formatVND(stats.total_confirmed_amount) }}</strong>
          <span class="stat-sub">Doanh thu nạp</span>
        </div>

        <div class="stat-card">
          <span class="stat-label">Tổng Coin phát hành</span>
          <strong class="stat-val text-coin"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ stats.total_issued_coins.toLocaleString('vi-VN') }}</strong>
          <span class="stat-sub">Coin thực tế</span>
        </div>
      </section>

      <!-- Section 11.2: Filter & Search Bar -->
      <section class="filters-card">
        <div class="filters-row">
          <!-- Search input -->
          <div class="filter-item search-item">
            <label class="filter-label" for="search-input">Tìm kiếm</label>
            <div class="input-with-icon">
              <span class="input-icon" aria-hidden="true"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span>
              <input
                id="search-input"
                v-model="searchQuery"
                type="text"
                class="form-input"
                placeholder="Mã đơn (#BT...), tên người dùng, email..."
                @keyup.enter="handleSearch"
              />
            </div>
          </div>

          <!-- Status filter -->
          <div class="filter-item">
            <label class="filter-label" for="status-filter">Trạng thái</label>
            <select id="status-filter" v-model="statusFilter" class="form-select" @change="handleSearch">
              <option value="all">Tất cả trạng thái</option>
              <option value="pending">Chờ chuyển khoản</option>
              <option value="awaiting_verification">Chờ xác minh</option>
              <option value="paid">Đã thanh toán</option>
              <option value="expired">Hết hạn</option>
              <option value="cancelled">Đã hủy</option>
              <option value="rejected">Bị từ chối</option>
            </select>
          </div>

          <!-- Date from -->
          <div class="filter-item">
            <label class="filter-label" for="date-start">Từ ngày</label>
            <input
              id="date-start"
              v-model="startDate"
              type="date"
              class="form-input date-input"
              @change="handleSearch"
            />
          </div>

          <!-- Date to -->
          <div class="filter-item">
            <label class="filter-label" for="date-end">Đến ngày</label>
            <input
              id="date-end"
              v-model="endDate"
              type="date"
              class="form-input date-input"
              @change="handleSearch"
            />
          </div>

          <!-- Filter buttons -->
          <div class="filter-actions">
            <button type="button" class="btn-filter-apply" @click="handleSearch">
              Lọc
            </button>
            <button type="button" class="btn-filter-reset" @click="handleResetFilters">
              Đặt lại
            </button>
          </div>
        </div>
      </section>

      <!-- Orders List Table -->
      <section class="table-card">
        <div v-if="isLoading" class="table-loading" aria-busy="true">
          <div class="spinner"></div>
          <p>Đang tải danh sách đơn hàng...</p>
        </div>

        <div v-else-if="orders.length === 0" class="table-empty">
          <span class="empty-icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></span>
          <h3>Không tìm thấy đơn nạp Coin nào</h3>
          <p>Thử thay đổi bộ lọc tìm kiếm hoặc trạng thái đơn hàng.</p>
        </div>

        <div v-else class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th scope="col">ID</th>
                <th scope="col">Mã giao dịch</th>
                <th scope="col">Người dùng</th>
                <th scope="col">Gói Coin</th>
                <th scope="col" class="text-right">Số tiền</th>
                <th scope="col">Thời gian</th>
                <th scope="col" class="text-center">Trạng thái</th>
                <th scope="col">Quản trị viên xử lý</th>
                <th scope="col" class="text-right">Thao tác</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="order in orders" :key="order.id">
                <td class="text-muted">#{{ order.id }}</td>
                <td>
                  <strong class="order-code-text font-mono">#{{ order.order_code }}</strong>
                </td>
                <td>
                  <div class="user-cell">
                    <strong class="user-name">{{ order.user?.name || 'Người dùng' }}</strong>
                    <span class="user-email text-muted">{{ order.user?.email }}</span>
                  </div>
                </td>
                <td>
                  <span class="badge-coins"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ order.coin_amount }} Coin</span>
                </td>
                <td class="text-right">
                  <strong class="order-amount-text">{{ formatVND(order.payment_amount) }}</strong>
                </td>
                <td>
                  <div class="time-cell">
                    <span>{{ formatDate(order.created_at) }}</span>
                    <span v-if="order.expires_at && order.status !== 'awaiting_verification'" class="time-exp text-muted">
                      Hết hạn: {{ formatDate(order.expires_at) }}
                    </span>
                  </div>
                </td>
                <td class="text-center">
                  <span class="status-badge" :class="formatStatus(order).class">
                    {{ formatStatus(order).label }}
                  </span>
                </td>
                <td>
                  <span v-if="order.verifier" class="verifier-name text-muted">
                    <i class="fa-solid fa-user" aria-hidden="true"></i> {{ order.verifier.name }}
                  </span>
                  <span v-else class="text-muted">—</span>
                </td>
                <td class="text-right">
                  <div class="action-buttons-group">
                    <button
                      type="button"
                      class="btn-action btn-view"
                      title="Xem chi tiết đơn hàng"
                      @click="handleViewDetail(order)"
                    >
                      Chi tiết
                    </button>

                    <button
                      v-if="canAct(order)"
                      type="button"
                      class="btn-action btn-confirm"
                      title="Duyệt đơn nạp Coin"
                      @click="openConfirmModal(order)"
                    >
                      Duyệt
                    </button>

                    <button
                      v-if="canAct(order)"
                      type="button"
                      class="btn-action btn-reject"
                      title="Từ chối đơn nạp Coin"
                      @click="openRejectModal(order)"
                    >
                      Từ chối
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>

          <!-- Pagination Bar -->
          <nav v-if="totalPages > 1" class="pagination-bar" aria-label="Phân trang danh sách đơn nạp">
            <span class="total-count-text">Tổng cộng: {{ totalItems }} đơn hàng</span>
            <div class="pagination-controls">
              <button
                type="button"
                class="btn-page"
                :disabled="currentPage <= 1 || isLoading"
                @click="handlePageChange(currentPage - 1)"
              >
                ‹ Trước
              </button>
              <span class="page-indicator">Trang {{ currentPage }} / {{ totalPages }}</span>
              <button
                type="button"
                class="btn-page"
                :disabled="currentPage >= totalPages || isLoading"
                @click="handlePageChange(currentPage + 1)"
              >
                Sau ›
              </button>
            </div>
          </nav>
        </div>
      </section>

      <!-- Modal 11.3: Chi tiết đơn hàng -->
      <div
        v-if="isDetailModalOpen && selectedOrder"
        class="modal-backdrop"
        role="dialog"
        aria-modal="true"
        aria-labelledby="detail-modal-title"
        @click.self="isDetailModalOpen = false"
      >
        <div class="modal-card modal-detail-card">
          <div class="modal-header">
            <div class="detail-header-left">
              <h3 id="detail-modal-title" class="modal-title">
                Chi tiết Đơn nạp Coin #{{ selectedOrder.order_code }}
              </h3>
              <span class="status-badge" :class="formatStatus(selectedOrder).class">
                {{ formatStatus(selectedOrder).label }}
              </span>
            </div>
            <button
              type="button"
              class="modal-close-btn"
              @click="isDetailModalOpen = false"
            >
              <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
          </div>

          <div class="modal-body detail-modal-body">
            <!-- Grid 2 cols -->
            <div class="detail-grid">
              <div class="detail-col">
                <h4 class="col-heading">Thông tin người nạp</h4>
                <div class="detail-kv">
                  <span class="k">Người dùng:</span>
                  <span class="v font-bold">{{ selectedOrder.user?.name }}</span>
                </div>
                <div class="detail-kv">
                  <span class="k">Email:</span>
                  <span class="v">{{ selectedOrder.user?.email }}</span>
                </div>
                <div class="detail-kv">
                  <span class="k">User ID:</span>
                  <span class="v">#{{ selectedOrder.user_id }}</span>
                </div>

                <h4 class="col-heading mt-md">Giao dịch nạp Coin</h4>
                <div class="detail-kv">
                  <span class="k">Gói Coin:</span>
                  <span class="v font-bold text-coin"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ selectedOrder.coin_amount }} Coin</span>
                </div>
                <div class="detail-kv">
                  <span class="k">Số tiền phải thu:</span>
                  <span class="v font-bold text-price">{{ formatVND(selectedOrder.payment_amount) }}</span>
                </div>
                <div class="detail-kv">
                  <span class="k">Mã giao dịch:</span>
                  <span class="v font-mono text-accent">#{{ selectedOrder.order_code }}</span>
                </div>
                <div class="detail-kv">
                  <span class="k">Nội dung CK:</span>
                  <span class="v font-mono text-warning font-bold">{{ selectedOrder.transfer_content }}</span>
                </div>
              </div>

              <div class="detail-col">
                <h4 class="col-heading">Tài khoản ngân hàng nhận</h4>
                <div class="detail-kv">
                  <span class="k">Ngân hàng:</span>
                  <span class="v">{{ selectedOrder.bank_code }}</span>
                </div>
                <div class="detail-kv">
                  <span class="k">Số tài khoản:</span>
                  <span class="v font-mono">{{ selectedOrder.bank_account_number }}</span>
                </div>
                <div class="detail-kv">
                  <span class="k">Chủ tài khoản:</span>
                  <span class="v text-uppercase">{{ selectedOrder.bank_account_name }}</span>
                </div>

                <h4 class="col-heading mt-md">Thời gian & Xử lý</h4>
                <div class="detail-kv">
                  <span class="k">Tạo đơn lúc:</span>
                  <span class="v">{{ formatDate(selectedOrder.created_at) }}</span>
                </div>
                <div class="detail-kv">
                  <span class="k">Hạn QR:</span>
                  <span class="v">{{ formatDate(selectedOrder.expires_at) }}</span>
                </div>
                <div v-if="selectedOrder.paid_at" class="detail-kv">
                  <span class="k">Xác nhận lúc:</span>
                  <span class="v text-success">{{ formatDate(selectedOrder.paid_at) }}</span>
                </div>
                <div v-if="selectedOrder.verifier" class="detail-kv">
                  <span class="k">Quản trị viên duyệt:</span>
                  <span class="v">{{ selectedOrder.verifier.name }}</span>
                </div>
                <div v-if="selectedOrder.bank_reference" class="detail-kv">
                  <span class="k">Mã tham chiếu:</span>
                  <span class="v font-mono">{{ selectedOrder.bank_reference }}</span>
                </div>
                <div v-if="selectedOrder.rejection_reason" class="detail-kv">
                  <span class="k">Lý do từ chối:</span>
                  <span class="v text-danger">{{ selectedOrder.rejection_reason }}</span>
                </div>
              </div>
            </div>

            <!-- Audit Trail History -->
            <div v-if="selectedOrder.audits && selectedOrder.audits.length > 0" class="audits-section">
              <h4 class="col-heading">Nhật ký xử lý</h4>
              <div class="audits-list">
                <div v-for="audit in selectedOrder.audits" :key="audit.id" class="audit-item">
                  <span class="audit-time">{{ formatDate(audit.created_at) }}</span>
                  <span class="audit-action-badge">{{ auditActionLabel(audit.action) }}</span>
                  <span class="audit-reason">{{ audit.reason || '—' }}</span>
                  <span v-if="audit.admin" class="audit-admin text-muted">Bởi: {{ audit.admin.name }}</span>
                </div>
              </div>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn-cancel" @click="isDetailModalOpen = false">
              Đóng
            </button>
            <div v-if="selectedOrder && canAct(selectedOrder)" class="footer-actions">
              <button type="button" class="btn-reject-modal" @click="openRejectModal(selectedOrder)">
                Từ chối
              </button>
              <button type="button" class="btn-confirm-modal" @click="openConfirmModal(selectedOrder)">
                Duyệt
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal 11.4: Xác nhận duyệt giao dịch -->
      <div
        v-if="isConfirmModalOpen && selectedOrder"
        class="modal-backdrop"
        role="dialog"
        aria-modal="true"
        aria-labelledby="confirm-modal-title"
        @click.self="isConfirmModalOpen = false"
      >
        <div class="modal-card modal-confirm-card">
          <div class="modal-header">
            <h3 id="confirm-modal-title" class="modal-title text-success">
              XÁC NHẬN DUYỆT GIAO DỊCH
            </h3>
            <button
              type="button"
              class="modal-close-btn"
              :disabled="isSubmittingAction"
              @click="isConfirmModalOpen = false"
            >
              <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
          </div>

          <div class="modal-body">
            <div class="confirm-summary-box">
              <p class="confirm-warning-note">
                Vui lòng đối chiếu chắc chắn số tiền trước khi xác nhận cộng Coin.
              </p>

              <div class="summary-line">
                <span class="label">Người nạp:</span>
                <strong class="value">{{ selectedOrder.user?.name || 'Người nạp' }}</strong>
              </div>
              <div class="summary-line">
                <span class="label">Số tiền thực nhận:</span>
                <strong class="value text-success font-price">{{ formatVND(selectedOrder.payment_amount) }}</strong>
              </div>
              <div class="summary-line">
                <span class="label">Số Coin sẽ cộng:</span>
                <strong class="value text-coin"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ selectedOrder.coin_amount }} Coin</strong>
              </div>

              <div class="summary-divider" role="separator"></div>

              <div class="summary-field-row">
                <div class="field-meta">
                  <span class="label">Mã giao dịch:</span>
                  <button
                    type="button"
                    class="btn-copy-chip"
                    title="Sao chép mã giao dịch"
                    @click="copyText(selectedOrder.order_code, 'order_code')"
                  >
                    <template v-if="copiedField === 'order_code'"><i class="fa-solid fa-check" aria-hidden="true"></i> Đã sao chép</template><template v-else><i class="fa-solid fa-clipboard" aria-hidden="true"></i> Sao chép</template>
                  </button>
                </div>
                <div class="field-value-display font-mono text-accent">
                  {{ selectedOrder.order_code }}
                </div>
              </div>

              <div class="summary-field-row mt-sm">
                <div class="field-meta">
                  <span class="label">Nội dung chuyển khoản:</span>
                  <button
                    type="button"
                    class="btn-copy-chip"
                    title="Sao chép nội dung chuyển khoản"
                    @click="copyText(selectedOrder.transfer_content, 'transfer_content')"
                  >
                    <template v-if="copiedField === 'transfer_content'"><i class="fa-solid fa-check" aria-hidden="true"></i> Đã sao chép</template><template v-else><i class="fa-solid fa-clipboard" aria-hidden="true"></i> Sao chép</template>
                  </button>
                </div>
                <div class="field-value-display font-mono text-warning transfer-content-wrap">
                  {{ selectedOrder.transfer_content }}
                </div>
              </div>
            </div>

            <div v-if="modalErrorMessage" class="alert-box alert-error mt-sm">
              {{ modalErrorMessage }}
            </div>

            <div class="summary-divider mt-md" role="separator"></div>

            <div class="form-group mt-md">
              <label class="form-label" for="actual-amount-display">Số tiền thực tế nhận được:</label>
              <input
                id="actual-amount-display"
                type="text"
                class="form-input font-bold text-success"
                :value="formatVND(selectedOrder.payment_amount)"
                readonly
                disabled
              />
              <span class="field-hint">Số tiền hệ thống ghi nhận đối chiếu với tài khoản ngân hàng.</span>
            </div>

            <div class="form-group mt-sm">
              <label class="form-label" for="bank-ref-input">Mã tham chiếu ngân hàng (Tùy chọn):</label>
              <input
                id="bank-ref-input"
                v-model="bankReferenceInput"
                type="text"
                class="form-input font-mono"
                placeholder="VD: FT26112998765432, 1234567..."
                :disabled="isSubmittingAction"
              />
              <span class="field-hint">Giúp đối chiếu và chống xác nhận trùng lặp giao dịch.</span>
            </div>

            <div class="form-group mt-sm">
              <label class="form-label" for="admin-note-input">Ghi chú đối chiếu (Tùy chọn):</label>
              <input
                id="admin-note-input"
                v-model="adminNoteInput"
                type="text"
                class="form-input"
                placeholder="Ghi chú nội bộ..."
                :disabled="isSubmittingAction"
              />
            </div>
          </div>

          <div class="modal-footer">
            <button
              type="button"
              class="btn-cancel"
              :disabled="isSubmittingAction"
              @click="isConfirmModalOpen = false"
            >
              Hủy
            </button>
            <button
              type="button"
              class="btn-confirm-execute"
              :disabled="isSubmittingAction"
              @click="executeConfirm"
            >
              {{ isSubmittingAction ? 'Đang xử lý...' : 'Xác nhận duyệt' }}
            </button>
          </div>
        </div>
      </div>

      <!-- Modal 11.5: Từ chối giao dịch -->
      <div
        v-if="isRejectModalOpen && selectedOrder"
        class="modal-backdrop"
        role="dialog"
        aria-modal="true"
        aria-labelledby="reject-modal-title"
        @click.self="isRejectModalOpen = false"
      >
        <div class="modal-card modal-reject-card">
          <div class="modal-header">
            <h3 id="reject-modal-title" class="modal-title text-danger">
              <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Từ chối đơn nạp Coin – Đơn #{{ selectedOrder.order_code }}
            </h3>
            <button
              type="button"
              class="modal-close-btn"
              :disabled="isSubmittingAction"
              @click="isRejectModalOpen = false"
            >
              <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
          </div>

          <div class="modal-body">
            <p class="text-muted">
              Đơn nạp Coin sẽ được chuyển sang trạng thái <strong>Bị từ chối</strong> và người dùng sẽ thấy lý do từ chối.
            </p>

            <div v-if="modalErrorMessage" class="alert-box alert-error mt-sm">
              {{ modalErrorMessage }}
            </div>

            <div class="form-group mt-md">
              <label class="form-label" for="reject-reason-input">
                Lý do từ chối <span class="text-danger">*</span>:
              </label>
              <textarea
                id="reject-reason-input"
                v-model="rejectReasonInput"
                rows="3"
                class="form-textarea"
                placeholder="VD: Không tìm thấy tiền vào tài khoản sau 24h đối chiếu, sai số tiền, v.v."
                :disabled="isSubmittingAction"
              ></textarea>
            </div>
          </div>

          <div class="modal-footer">
            <button
              type="button"
              class="btn-cancel"
              :disabled="isSubmittingAction"
              @click="isRejectModalOpen = false"
            >
              Hủy
            </button>
            <button
              type="button"
              class="btn-reject-execute"
              :disabled="isSubmittingAction || !rejectReasonInput.trim()"
              @click="executeReject"
            >
              {{ isSubmittingAction ? 'Đang xử lý...' : 'TỪ CHỐI GIAO DỊCH' }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>

<style scoped>
.admin-payment-page {
  padding: var(--spacing-xl);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-lg);
}

.page-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-md);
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

.btn-refresh {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 16px;
  border-radius: var(--radius-md, 8px);
  border: 1px solid rgba(255, 255, 255, 0.15);
  background: rgba(255, 255, 255, 0.05);
  color: #f1f5f9;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-refresh:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.1);
  border-color: #38bdf8;
}

.refresh-icon.is-spinning {
  display: inline-block;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to { transform: rotate(360deg); }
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

/* 11.1 Stats Grid */
.stats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: var(--spacing-md);
}

.stat-card {
  background: var(--color-bg-card, #151e32);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: var(--radius-lg, 12px);
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.stat-label {
  font-size: 12px;
  color: var(--color-text-muted, #94a3b8);
  text-transform: uppercase;
  font-weight: 600;
}

.stat-val {
  font-size: 22px;
  font-weight: 800;
}

.stat-sub {
  font-size: 11px;
  color: var(--color-text-muted, #64748b);
}

.text-primary { color: #38bdf8; }
.text-warning { color: #fbbf24; }
.text-success { color: #34d399; }
.text-muted { color: #94a3b8; }
.text-accent { color: #38bdf8; }
.text-coin { color: #f59e0b; }
.text-danger { color: #f87171; }

/* 11.2 Filters Card */
.filters-card {
  background: var(--color-bg-card, #151e32);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: var(--radius-lg, 12px);
  padding: var(--spacing-md) var(--spacing-lg);
}

.filters-row {
  display: flex;
  align-items: flex-end;
  flex-wrap: wrap;
  gap: var(--spacing-md);
}

.filter-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.search-item {
  flex: 1;
  min-width: 240px;
}

.filter-label {
  font-size: 12px;
  color: var(--color-text-muted, #94a3b8);
  font-weight: 600;
}

.input-with-icon {
  position: relative;
  display: flex;
  align-items: center;
}

.input-icon {
  position: absolute;
  left: 10px;
  font-size: 13px;
  color: #64748b;
  pointer-events: none;
}

.input-with-icon .form-input {
  padding-left: 32px;
}

.form-input,
.form-select,
.form-textarea {
  background: rgba(15, 23, 42, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: var(--radius-md, 8px);
  color: #f1f5f9;
  font-size: 13px;
  padding: 8px 12px;
  transition: all 0.2s ease;
  width: 100%;
}

.form-input:focus,
.form-select:focus,
.form-textarea:focus {
  border-color: #38bdf8;
  outline: none;
  box-shadow: 0 0 0 2px rgba(56, 189, 248, 0.2);
}

.date-input {
  min-width: 140px;
}

.filter-actions {
  display: flex;
  gap: var(--spacing-xs);
}

.btn-filter-apply {
  padding: 8px 16px;
  background: #38bdf8;
  color: #0f172a;
  border: none;
  border-radius: var(--radius-md, 8px);
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-filter-apply:hover {
  background: #0284c7;
}

.btn-filter-reset {
  padding: 8px 14px;
  background: transparent;
  color: var(--color-text-muted, #94a3b8);
  border: 1px solid rgba(255, 255, 255, 0.15);
  border-radius: var(--radius-md, 8px);
  font-size: 13px;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-filter-reset:hover {
  background: rgba(255, 255, 255, 0.08);
  color: #ffffff;
}

/* Table Card */
.table-card {
  background: var(--color-bg-card, #151e32);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: var(--radius-lg, 12px);
  overflow: hidden;
}

.table-loading,
.table-empty {
  padding: var(--spacing-3xl);
  text-align: center;
  color: var(--color-text-muted, #94a3b8);
}

.table-empty .empty-icon {
  font-size: 36px;
}

.table-empty h3 {
  margin: var(--spacing-sm) 0 4px;
  color: #f1f5f9;
}

.table-wrapper {
  overflow-x: auto;
}

.data-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.data-table th {
  background: rgba(15, 23, 42, 0.6);
  padding: 12px 16px;
  text-align: left;
  font-weight: 700;
  color: #94a3b8;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  white-space: nowrap;
}

.data-table td {
  padding: 12px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  color: #e2e8f0;
}

.data-table tr:hover {
  background: rgba(255, 255, 255, 0.02);
}

.order-code-text {
  color: #38bdf8;
}

.user-cell {
  display: flex;
  flex-direction: column;
}

.user-name {
  color: #f1f5f9;
}

.user-email {
  font-size: 11px;
}

.badge-coins {
  font-weight: 700;
  color: #f59e0b;
}

.order-amount-text {
  color: #38bdf8;
}

.time-cell {
  display: flex;
  flex-direction: column;
}

.time-exp {
  font-size: 11px;
}

.status-badge {
  display: inline-block;
  padding: 3px 8px;
  border-radius: 9999px;
  font-size: 11px;
  font-weight: 700;
}

.status-pending { background: rgba(245, 158, 11, 0.15); color: #fbbf24; }
.status-awaiting { background: rgba(56, 189, 248, 0.15); color: #38bdf8; }
.status-paid { background: rgba(16, 185, 129, 0.15); color: #34d399; }
.status-expired { background: rgba(100, 116, 139, 0.2); color: #94a3b8; }
.status-cancelled { background: rgba(239, 68, 68, 0.15); color: #f87171; }
.status-rejected { background: rgba(239, 68, 68, 0.2); color: #fca5a5; }

.action-buttons-group {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.btn-action {
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
  border: 1px solid transparent;
}

.btn-view {
  background: rgba(56, 189, 248, 0.1);
  border-color: rgba(56, 189, 248, 0.3);
  color: #38bdf8;
}

.btn-view:hover {
  background: rgba(56, 189, 248, 0.2);
  color: #ffffff;
}

.btn-confirm {
  background: rgba(16, 185, 129, 0.12);
  border-color: rgba(16, 185, 129, 0.3);
  color: #34d399;
}

.btn-confirm:hover {
  background: rgba(16, 185, 129, 0.25);
  color: #ffffff;
}

.btn-reject {
  background: rgba(239, 68, 68, 0.1);
  border-color: rgba(239, 68, 68, 0.25);
  color: #f87171;
}

.btn-reject:hover {
  background: rgba(239, 68, 68, 0.2);
  color: #ffffff;
}

.pagination-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 18px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  font-size: 13px;
  color: var(--color-text-muted, #94a3b8);
}

.pagination-controls {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
}

.btn-page {
  padding: 4px 12px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.15);
  background: rgba(255, 255, 255, 0.05);
  color: #f1f5f9;
  font-size: 12px;
  cursor: pointer;
}

.btn-page:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.1);
}

.btn-page:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

/* Modals */
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(11, 15, 25, 0.85);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1050;
  padding: clamp(24px, 4vh, 40px) 16px;
  overflow-y: auto;
}

.modal-card {
  background: var(--color-bg-card, #151e32);
  border: 1px solid rgba(56, 189, 248, 0.25);
  border-radius: var(--radius-lg, 14px);
  width: 100%;
  max-width: 580px;
  max-height: calc(100vh - 64px);
  max-height: calc(100dvh - 64px);
  display: flex;
  flex-direction: column;
  box-shadow: 0 20px 40px rgba(0, 0, 0, 0.6);
  overflow: hidden;
  margin: auto;
}

.modal-detail-card {
  max-width: 760px;
  max-height: min(90vh, 850px);
}

.modal-confirm-card {
  max-width: 580px;
  max-height: min(86vh, 760px);
}

.modal-reject-card {
  max-width: 540px;
  max-height: min(86vh, 580px);
}

.modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-md) var(--spacing-xl);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(15, 23, 42, 0.6);
}

.detail-header-left {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
}

.modal-title {
  margin: 0;
  font-size: 16px;
  font-weight: 700;
  color: #f1f5f9;
}

.modal-close-btn {
  background: transparent;
  border: none;
  color: #94a3b8;
  font-size: 16px;
  cursor: pointer;
  padding: 4px;
}

.modal-close-btn:hover {
  color: #ffffff;
}

.modal-body {
  padding: var(--spacing-lg) var(--spacing-xl);
  overflow-y: auto;
}

.detail-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-xl);
}

@media (max-width: 640px) {
  .detail-grid {
    grid-template-columns: 1fr;
    gap: var(--spacing-md);
  }
}

.col-heading {
  font-size: 13px;
  font-weight: 700;
  color: #38bdf8;
  text-transform: uppercase;
  margin: 0 0 8px;
}

.detail-kv {
  display: flex;
  justify-content: space-between;
  padding: 4px 0;
  font-size: 13px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.04);
}

.detail-kv .k {
  color: #94a3b8;
}

.detail-kv .v {
  color: #f1f5f9;
  text-align: right;
}

.font-mono { font-family: monospace; }
.font-bold { font-weight: 700; }
.text-uppercase { text-transform: uppercase; }

.audits-section {
  margin-top: var(--spacing-lg);
  padding-top: var(--spacing-md);
  border-top: 1px solid rgba(255, 255, 255, 0.08);
}

.audits-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.audit-item {
  display: flex;
  align-items: center;
  gap: var(--spacing-md);
  font-size: 12px;
  padding: 6px 10px;
  background: rgba(255, 255, 255, 0.02);
  border-radius: 6px;
}

.audit-time { color: #64748b; font-family: monospace; }
.audit-action-badge {
  padding: 2px 6px;
  background: rgba(56, 189, 248, 0.15);
  color: #38bdf8;
  border-radius: 4px;
  font-weight: 600;
}
.audit-reason { flex: 1; color: #cbd5e1; }

.modal-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-md) var(--spacing-xl);
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(15, 23, 42, 0.6);
}

.footer-actions {
  display: flex;
  gap: var(--spacing-md);
}

.btn-cancel {
  padding: 8px 16px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.15);
  background: transparent;
  color: #94a3b8;
  cursor: pointer;
  font-size: 13px;
}

.btn-cancel:hover { color: #ffffff; }

.btn-confirm-modal {
  padding: 8px 18px;
  border-radius: 8px;
  border: none;
  background: linear-gradient(135deg, #059669 0%, #10b981 100%);
  color: #ffffff;
  font-weight: 700;
  font-size: 13px;
  cursor: pointer;
}

.btn-reject-modal {
  padding: 8px 16px;
  border-radius: 8px;
  border: 1px solid rgba(239, 68, 68, 0.3);
  background: transparent;
  color: #f87171;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.confirm-summary-box {
  background: rgba(15, 23, 42, 0.8);
  border: 1px solid rgba(16, 185, 129, 0.25);
  border-radius: 8px;
  padding: var(--spacing-md);
  font-size: 13px;
}

.confirm-warning-note {
  margin: 0 0 12px;
  color: #fbbf24;
  font-weight: 600;
  font-size: 13px;
  line-height: 1.5;
}

.summary-divider {
  height: 1px;
  background: rgba(255, 255, 255, 0.1);
  margin: 12px 0;
}

.summary-field-row {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.field-meta {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.btn-copy-chip {
  padding: 2px 8px;
  font-size: 11px;
  font-weight: 600;
  border-radius: 4px;
  border: 1px solid rgba(56, 189, 248, 0.3);
  background: rgba(56, 189, 248, 0.1);
  color: #38bdf8;
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-copy-chip:hover {
  background: rgba(56, 189, 248, 0.2);
  border-color: #38bdf8;
}

.field-value-display {
  font-size: 14px;
  background: rgba(0, 0, 0, 0.3);
  padding: 8px 12px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.transfer-content-wrap {
  word-break: break-word;
  white-space: pre-wrap;
  line-height: 1.5;
}


.confirm-summary-box p { margin: 0 0 8px; color: #94a3b8; }

.btn-confirm-execute {
  padding: 10px 20px;
  border-radius: 8px;
  border: none;
  background: linear-gradient(135deg, #059669 0%, #10b981 100%);
  color: #ffffff;
  font-weight: 700;
  font-size: 13px;
  cursor: pointer;
}

.btn-reject-execute {
  padding: 10px 20px;
  border-radius: 8px;
  border: none;
  background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
  color: #ffffff;
  font-weight: 700;
  font-size: 13px;
  cursor: pointer;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.field-hint {
  font-size: 11px;
  color: #64748b;
}

.mt-sm { margin-top: 8px; }
.mt-md { margin-top: 14px; }

/* Responsive & Compact Styles for Confirm Modal */
.modal-confirm-card .modal-header,
.modal-reject-card .modal-header {
  padding: 14px 20px;
}

.modal-confirm-card .modal-body {
  padding: 14px 20px;
  overflow-y: auto;
}

.modal-confirm-card .modal-footer,
.modal-reject-card .modal-footer {
  padding: 12px 20px;
}

.modal-confirm-card .confirm-summary-box {
  padding: 10px 14px;
}

.modal-confirm-card .confirm-warning-note {
  margin: 0 0 8px;
  font-size: 12.5px;
  line-height: 1.4;
}

.modal-confirm-card .summary-divider {
  margin: 8px 0;
}

.modal-confirm-card .summary-divider.mt-md {
  margin: 10px 0;
}

.modal-confirm-card .summary-line {
  padding: 2px 0;
}

.modal-confirm-card .summary-field-row {
  gap: 3px;
}

.modal-confirm-card .field-value-display {
  padding: 6px 10px;
  font-size: 13px;
}

.modal-confirm-card .form-group.mt-md {
  margin-top: 10px;
}

.modal-confirm-card .form-group.mt-sm {
  margin-top: 8px;
}

.modal-confirm-card .form-input {
  padding: 8px 10px;
  font-size: 13px;
}
</style>
