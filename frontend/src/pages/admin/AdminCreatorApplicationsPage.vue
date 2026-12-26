<script setup lang="ts">
import { ref, onMounted, watch } from 'vue'
import { RouterLink } from 'vue-router'
import AdminLayout from '@/layouts/AdminLayout.vue'
import { AdminCreatorService } from '@/services/adminCreatorService'
import { getErrorMessage, isAxiosError } from '@/services/httpClient'
import type { CreatorApplication, CreatorApplicationStatus } from '@/types/creatorApplication'
import type { AdminCreatorApplicationStats } from '@/types/adminCreator'

// State
const applications = ref<CreatorApplication[]>([])
const isLoading = ref(true)
const isExporting = ref(false)
const errorMessage = ref<string | null>(null)
const successToast = ref<string | null>(null)

// Stats
const stats = ref<AdminCreatorApplicationStats>({
  all: 0,
  pending: 0,
  approved: 0,
  rejected: 0,
  canceled: 0,
})

// Filters & Pagination
const statusFilter = ref<'all' | CreatorApplicationStatus>('all')
const searchQuery = ref('')
const currentPage = ref(1)
const lastPage = ref(1)
const totalItems = ref(0)
const perPage = ref(15)

// Modals State
const showApproveModal = ref(false)
const showRejectModal = ref(false)
const targetApplication = ref<CreatorApplication | null>(null)
const rejectReason = ref('')
const rejectError = ref<string | null>(null)
const isActionSubmitting = ref(false)

// Toast timer
let toastTimer: ReturnType<typeof setTimeout> | null = null
function showToast(msg: string) {
  if (toastTimer) clearTimeout(toastTimer)
  successToast.value = msg
  toastTimer = setTimeout(() => {
    successToast.value = null
  }, 4000)
}

async function fetchApplications() {
  isLoading.value = true
  errorMessage.value = null

  try {
    const res = await AdminCreatorService.getApplications({
      page: currentPage.value,
      per_page: perPage.value,
      status: statusFilter.value,
      q: searchQuery.value.trim() || undefined,
    })

    applications.value = res.data
    stats.value = res.stats
    currentPage.value = res.meta.current_page
    lastPage.value = res.meta.last_page
    totalItems.value = res.meta.total
  } catch (err: unknown) {
    errorMessage.value = getErrorMessage(err, 'Không thể tải danh sách hồ sơ người sáng tác.')
  } finally {
    isLoading.value = false
  }
}

function handleSearch() {
  currentPage.value = 1
  fetchApplications()
}

function setStatusFilter(status: 'all' | CreatorApplicationStatus) {
  statusFilter.value = status
  currentPage.value = 1
  fetchApplications()
}

function goToPage(page: number) {
  if (page >= 1 && page <= lastPage.value && page !== currentPage.value) {
    currentPage.value = page
    fetchApplications()
  }
}

async function handleExport() {
  isExporting.value = true
  try {
    await AdminCreatorService.exportApplications({
      status: statusFilter.value !== 'all' ? statusFilter.value : undefined,
      q: searchQuery.value.trim() || undefined,
    })
    showToast('Xuất danh sách hồ sơ ra Excel thành công!')
  } catch (err: unknown) {
    errorMessage.value = getErrorMessage(err, 'Không thể xuất file Excel.')
  } finally {
    isExporting.value = false
  }
}

// Approve Flow
function openApproveModal(app: CreatorApplication) {
  targetApplication.value = app
  showApproveModal.value = true
}

async function confirmApprove() {
  if (!targetApplication.value) return
  isActionSubmitting.value = true
  errorMessage.value = null

  try {
    await AdminCreatorService.approveApplication(targetApplication.value.id)
    showApproveModal.value = false
    showToast(`Đã duyệt hồ sơ ${targetApplication.value.application_code}! Người dùng đã được cấp quyền Creator.`)
    await fetchApplications()
  } catch (err: unknown) {
    errorMessage.value = getErrorMessage(err, 'Không thể phê duyệt hồ sơ.')
  } finally {
    isActionSubmitting.value = false
  }
}

// Reject Flow
function openRejectModal(app: CreatorApplication) {
  targetApplication.value = app
  rejectReason.value = ''
  rejectError.value = null
  showRejectModal.value = true
}

async function confirmReject() {
  if (!targetApplication.value) return

  const reason = rejectReason.value.trim()
  if (!reason) {
    rejectError.value = 'Lý do từ chối là bắt buộc.'
    return
  }

  isActionSubmitting.value = true
  rejectError.value = null

  try {
    await AdminCreatorService.rejectApplication(targetApplication.value.id, {
      reason,
    })
    showRejectModal.value = false
    showToast(`Đã từ chối hồ sơ ${targetApplication.value.application_code}.`)
    await fetchApplications()
  } catch (err: unknown) {
    if (isAxiosError<{ message?: string }>(err) && err.response?.data?.message) {
      rejectError.value = err.response.data.message
    } else {
      rejectError.value = getErrorMessage(err, 'Không thể từ chối hồ sơ.')
    }
  } finally {
    isActionSubmitting.value = false
  }
}

function formatDate(iso: string | null | undefined): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (isNaN(d.getTime())) return iso
  return d.toLocaleString('vi-VN', {
    hour: '2-digit',
    minute: '2-digit',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
  })
}

function getStatusBadgeClass(status: string): string {
  switch (status) {
    case 'pending':
      return 'badge-pending'
    case 'approved':
      return 'badge-approved'
    case 'rejected':
      return 'badge-rejected'
    case 'canceled':
      return 'badge-canceled'
    default:
      return 'badge-default'
  }
}

function getStatusLabel(status: string): string {
  switch (status) {
    case 'pending':
      return 'Chờ duyệt'
    case 'approved':
      return 'Đã duyệt'
    case 'rejected':
      return 'Từ chối'
    case 'canceled':
      return 'Đã hủy'
    default:
      return 'Khác'
  }
}

// Watch filters
watch(perPage, () => {
  currentPage.value = 1
  fetchApplications()
})

onMounted(() => {
  document.title = 'Quản lý Hồ sơ người sáng tác — Quản trị BlueToon'
  fetchApplications()
})
</script>

<template>
  <AdminLayout>
    <div class="admin-applications-page">
      <!-- Page Header -->
      <header class="page-header">
        <div class="header-left">
          <h1 class="page-title">Hồ sơ Đăng ký người sáng tác</h1>
          <p class="page-subtitle">Xét duyệt và quản lý các hồ sơ đăng ký trở thành tác giả truyện tranh trên BlueToon.</p>
        </div>
        <div class="header-right">
          <button
            type="button"
            class="btn-export"
            :disabled="isExporting || isLoading"
            @click="handleExport"
          >
            <span v-if="isExporting" class="spinner-small" aria-hidden="true"></span>
            <span v-else class="btn-icon" aria-hidden="true"><i class="fa-solid fa-chart-column" aria-hidden="true"></i></span>
            <span>{{ isExporting ? 'Đang xuất file...' : 'Xuất Excel (.xlsx)' }}</span>
          </button>
        </div>
      </header>

      <!-- Toast & Error Banners -->
      <div v-if="successToast" class="alert alert-success" role="alert">
        <span class="alert-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
        <span>{{ successToast }}</span>
      </div>

      <div v-if="errorMessage" class="alert alert-danger" role="alert">
        <span class="alert-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span>{{ errorMessage }}</span>
        <button type="button" class="alert-close" aria-label="Đóng" @click="errorMessage = null"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>

      <!-- Stats Tabs Row -->
      <section class="stats-tabs" aria-label="Thống kê trạng thái">
        <button
          type="button"
          class="stat-tab-item"
          :class="{ active: statusFilter === 'all' }"
          @click="setStatusFilter('all')"
        >
          <span class="tab-label">Tất cả</span>
          <span class="tab-count count-all">{{ stats.all }}</span>
        </button>

        <button
          type="button"
          class="stat-tab-item"
          :class="{ active: statusFilter === 'pending' }"
          @click="setStatusFilter('pending')"
        >
          <span class="tab-label">Chờ duyệt</span>
          <span class="tab-count badge-pending">{{ stats.pending }}</span>
        </button>

        <button
          type="button"
          class="stat-tab-item"
          :class="{ active: statusFilter === 'approved' }"
          @click="setStatusFilter('approved')"
        >
          <span class="tab-label">Đã duyệt</span>
          <span class="tab-count badge-approved">{{ stats.approved }}</span>
        </button>

        <button
          type="button"
          class="stat-tab-item"
          :class="{ active: statusFilter === 'rejected' }"
          @click="setStatusFilter('rejected')"
        >
          <span class="tab-label">Từ chối</span>
          <span class="tab-count badge-rejected">{{ stats.rejected }}</span>
        </button>

        <button
          type="button"
          class="stat-tab-item"
          :class="{ active: statusFilter === 'canceled' }"
          @click="setStatusFilter('canceled')"
        >
          <span class="tab-label">Đã hủy</span>
          <span class="tab-count badge-canceled">{{ stats.canceled }}</span>
        </button>
      </section>

      <!-- Filter Controls Bar -->
      <div class="toolbar-card">
        <form class="search-box" @submit.prevent="handleSearch">
          <span class="search-icon" aria-hidden="true"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span>
          <input
            v-model="searchQuery"
            type="text"
            class="search-input"
            placeholder="Tìm theo mã hồ sơ, bút danh, tên, email..."
          />
          <button
            v-if="searchQuery"
            type="button"
            class="search-clear"
            aria-label="Xóa tìm kiếm"
            @click="searchQuery = ''; handleSearch()"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
          <button type="submit" class="btn-search">Tìm kiếm</button>
        </form>

        <div class="per-page-select-wrap">
          <label for="app-per-page" class="control-label">Hiển thị:</label>
          <select id="app-per-page" v-model="perPage" class="select-input">
            <option :value="15">15 / trang</option>
            <option :value="30">30 / trang</option>
            <option :value="50">50 / trang</option>
          </select>
        </div>
      </div>

      <!-- Data Table Section -->
      <div class="table-card">
        <div v-if="isLoading" class="table-loading" aria-busy="true">
          <div class="spinner" aria-hidden="true"></div>
          <p>Đang tải danh sách hồ sơ...</p>
        </div>

        <div v-else-if="applications.length === 0" class="table-empty">
          <span class="empty-icon"><i class="fa-solid fa-clipboard" aria-hidden="true"></i></span>
          <p class="empty-text">Không tìm thấy hồ sơ đăng ký nào phù hợp với bộ lọc.</p>
        </div>

        <div v-else class="table-responsive">
          <table class="data-table">
            <thead>
              <tr>
                <th style="width: 120px;">Mã hồ sơ</th>
                <th>Người đăng ký</th>
                <th>Bút danh</th>
                <th style="width: 80px;">Phiên bản</th>
                <th style="width: 140px;">Ngày nộp</th>
                <th style="width: 130px;">Trạng thái</th>
                <th style="width: 220px; text-align: right;">Thao tác</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="app in applications" :key="app.id" class="table-row">
                <td>
                  <RouterLink
                    :to="`/admin/creator-applications/${app.id}`"
                    class="code-link"
                    title="Xem chi tiết hồ sơ"
                  >
                    {{ app.application_code }}
                  </RouterLink>
                </td>
                <td>
                  <div class="user-text">
                    <span class="user-name">{{ app.user?.name || 'N/A' }}</span>
                    <span class="user-email">{{ app.user?.email || 'N/A' }}</span>
                  </div>
                </td>
                <td>
                  <span class="pen-name-badge">
                    <span class="pen-icon"><i class="fa-solid fa-pen-nib" aria-hidden="true"></i></span>
                    <strong>{{ app.pen_name }}</strong>
                  </span>
                </td>
                <td>
                  <span class="version-tag">v{{ app.version }}</span>
                </td>
                <td>
                  <span class="text-muted">{{ formatDate(app.created_at) }}</span>
                </td>
                <td>
                  <span class="status-pill" :class="getStatusBadgeClass(app.status)">
                    <span class="pill-dot"></span>
                    {{ getStatusLabel(app.status) }}
                  </span>
                </td>
                <td style="text-align: right;">
                  <div class="row-actions">
                    <RouterLink
                      :to="`/admin/creator-applications/${app.id}`"
                      class="btn-view-detail"
                      title="Xem chi tiết & So sánh"
                    >
                      Chi tiết &rarr;
                    </RouterLink>

                    <!-- Quick Actions for PENDING -->
                    <template v-if="app.status === 'pending'">
                      <button
                        type="button"
                        class="btn-action btn-approve"
                        title="Duyệt hồ sơ"
                        @click="openApproveModal(app)"
                      >
                        Duyệt
                      </button>
                      <button
                        type="button"
                        class="btn-action btn-reject"
                        title="Từ chối hồ sơ"
                        @click="openRejectModal(app)"
                      >
                        Từ chối
                      </button>
                    </template>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Pagination Bar -->
        <div v-if="!isLoading && totalItems > 0" class="table-pagination">
          <span class="pagination-info">
            Hiển thị {{ (currentPage - 1) * perPage + 1 }}–{{ Math.min(currentPage * perPage, totalItems) }} trên tổng số {{ totalItems }} hồ sơ
          </span>

          <div class="pagination-buttons">
            <button
              type="button"
              class="btn-page"
              :disabled="currentPage <= 1"
              @click="goToPage(currentPage - 1)"
            >
              <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Trước
            </button>
            <span class="page-indicator">Trang {{ currentPage }} / {{ lastPage }}</span>
            <button
              type="button"
              class="btn-page"
              :disabled="currentPage >= lastPage"
              @click="goToPage(currentPage + 1)"
            >
              Sau <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Approve Confirmation Modal -->
    <div
      v-if="showApproveModal"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="approve-modal-title"
    >
      <div class="modal-card">
        <div class="modal-header">
          <h3 id="approve-modal-title" class="modal-title">Phê duyệt hồ sơ người sáng tác</h3>
          <button
            type="button"
            class="modal-close"
            :disabled="isActionSubmitting"
            @click="showApproveModal = false"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </div>
        <div class="modal-body">
          <p>
            Bạn có chắc chắn muốn phê duyệt hồ sơ <strong>{{ targetApplication?.application_code }}</strong> cho tác giả <strong>{{ targetApplication?.pen_name }}</strong>?
          </p>
          <div class="info-callout">
            <p><strong>Hiệu lực:</strong> Tài khoản người dùng sẽ được nâng cấp vai trò thành <code>creator</code>, cấp mã tác giả <code>CR-xxxxxx</code> và mở khóa quyền truy cập Kênh sáng tác.</p>
          </div>
        </div>
        <div class="modal-footer">
          <button
            type="button"
            class="btn btn-outline"
            :disabled="isActionSubmitting"
            @click="showApproveModal = false"
          >
            Hủy bỏ
          </button>
          <button
            type="button"
            class="btn btn-success"
            :disabled="isActionSubmitting"
            @click="confirmApprove"
          >
            <span v-if="isActionSubmitting" class="spinner-sm" aria-hidden="true"></span>
            <span>{{ isActionSubmitting ? 'Đang duyệt...' : 'Xác nhận duyệt hồ sơ' }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Reject Modal -->
    <div
      v-if="showRejectModal"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="reject-modal-title"
    >
      <div class="modal-card">
        <div class="modal-header">
          <h3 id="reject-modal-title" class="modal-title">Từ chối hồ sơ người sáng tác</h3>
          <button
            type="button"
            class="modal-close"
            :disabled="isActionSubmitting"
            @click="showRejectModal = false"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </div>
        <div class="modal-body">
          <p>
            Vui lòng nhập lý do từ chối hồ sơ <strong>{{ targetApplication?.application_code }}</strong> (Bắt buộc):
          </p>
          <div class="form-group" :class="{ 'has-error': !!rejectError }">
            <textarea
              v-model="rejectReason"
              class="form-control"
              rows="4"
              placeholder="Nêu rõ lý do chưa đạt tiêu chuẩn để tác giả biết và chỉnh sửa bổ sung..."
              maxlength="1000"
              :disabled="isActionSubmitting"
            ></textarea>
            <p v-if="rejectError" class="error-text" role="alert">{{ rejectError }}</p>
          </div>
        </div>
        <div class="modal-footer">
          <button
            type="button"
            class="btn btn-outline"
            :disabled="isActionSubmitting"
            @click="showRejectModal = false"
          >
            Hủy bỏ
          </button>
          <button
            type="button"
            class="btn btn-danger"
            :disabled="isActionSubmitting"
            @click="confirmReject"
          >
            <span v-if="isActionSubmitting" class="spinner-sm" aria-hidden="true"></span>
            <span>{{ isActionSubmitting ? 'Đang xử lý...' : 'Xác nhận từ chối' }}</span>
          </button>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>

<style scoped>
.admin-applications-page {
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}

/* Page Header */
.page-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 1.5rem;
  flex-wrap: wrap;
}

.page-title {
  margin: 0 0 0.375rem;
  font-size: 1.75rem;
  font-weight: 700;
  color: #f1f5f9;
  letter-spacing: -0.02em;
}

.page-subtitle {
  margin: 0;
  font-size: 0.9375rem;
  color: #94a3b8;
  max-width: 650px;
  line-height: 1.5;
}

.btn-export {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.625rem 1.125rem;
  background-color: #1e293b;
  color: #38bdf8;
  border: 1px solid #334155;
  border-radius: 8px;
  font-size: 0.875rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-export:hover:not(:disabled) {
  background-color: #0284c7;
  color: #ffffff;
  border-color: #0284c7;
}

.btn-export:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.spinner-small {
  width: 14px;
  height: 14px;
  border: 2px solid rgba(56, 189, 248, 0.3);
  border-top-color: #38bdf8;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

/* Stats Tabs */
.stats-tabs {
  display: flex;
  gap: 0.75rem;
  flex-wrap: wrap;
}

.stat-tab-item {
  display: inline-flex;
  align-items: center;
  gap: 0.625rem;
  padding: 0.625rem 1rem;
  background-color: #1e293b;
  border: 1px solid #334155;
  border-radius: 8px;
  color: #94a3b8;
  font-size: 0.875rem;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.2s ease;
}

.stat-tab-item:hover {
  border-color: #475569;
  color: #e2e8f0;
}

.stat-tab-item.active {
  background-color: #0f172a;
  border-color: #38bdf8;
  color: #38bdf8;
  font-weight: 600;
}

.tab-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 20px;
  padding: 0 0.375rem;
  border-radius: 9999px;
  font-size: 0.75rem;
  font-weight: 700;
}

.count-all {
  background-color: #334155;
  color: #cbd5e1;
}

/* Toolbar */
.toolbar-card {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
  padding: 1rem 1.25rem;
  background-color: #1e293b;
  border: 1px solid #334155;
  border-radius: 10px;
  flex-wrap: wrap;
}

.search-box {
  position: relative;
  display: flex;
  align-items: center;
  flex: 1;
  min-width: 280px;
  gap: 0.5rem;
}

.search-icon {
  position: absolute;
  left: 0.875rem;
  color: #64748b;
  pointer-events: none;
}

.search-input {
  flex: 1;
  padding: 0.5625rem 2.25rem 0.5625rem 2.5rem;
  background-color: #0f172a;
  border: 1px solid #334155;
  border-radius: 6px;
  color: #f1f5f9;
  font-size: 0.875rem;
  outline: none;
  transition: border-color 0.2s;
}

.search-input:focus {
  border-color: #38bdf8;
}

.search-clear {
  position: absolute;
  right: 6.25rem;
  background: transparent;
  border: none;
  color: #94a3b8;
  cursor: pointer;
  padding: 0.25rem;
  font-size: 0.875rem;
}

.btn-search {
  padding: 0.5625rem 1rem;
  background-color: #0284c7;
  color: #ffffff;
  border: none;
  border-radius: 6px;
  font-size: 0.875rem;
  font-weight: 600;
  cursor: pointer;
  transition: background-color 0.2s;
}

.btn-search:hover {
  background-color: #0369a1;
}

.toolbar-controls {
  display: flex;
  align-items: center;
  gap: 0.75rem;
}

.per-page-select-wrap {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.control-label {
  font-size: 0.8125rem;
  color: #94a3b8;
}

.select-input {
  padding: 0.5rem 0.75rem;
  background-color: #0f172a;
  border: 1px solid #334155;
  border-radius: 6px;
  color: #f1f5f9;
  font-size: 0.875rem;
  outline: none;
}

/* Table Card */
.table-card {
  background-color: #1e293b;
  border: 1px solid #334155;
  border-radius: 10px;
  overflow: hidden;
}

.table-loading,
.table-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 4rem 2rem;
  text-align: center;
  color: #94a3b8;
}

.empty-icon {
  font-size: 3rem;
  margin-bottom: 0.75rem;
}

/* Table */
.table-responsive {
  width: 100%;
  overflow-x: auto;
}

.data-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
  font-size: 0.875rem;
}

.data-table th {
  padding: 0.875rem 1rem;
  background-color: #0f172a;
  color: #94a3b8;
  font-weight: 600;
  font-size: 0.75rem;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  border-bottom: 1px solid #334155;
}

.data-table td {
  padding: 1rem;
  border-bottom: 1px solid #334155;
  color: #cbd5e1;
  vertical-align: middle;
}

.table-row:hover {
  background-color: rgba(51, 65, 85, 0.4);
}

.code-link {
  font-family: monospace;
  font-weight: 700;
  color: #38bdf8;
  text-decoration: none;
  padding: 0.25rem 0.5rem;
  background-color: rgba(56, 189, 248, 0.1);
  border-radius: 4px;
}

.code-link:hover {
  text-decoration: underline;
  background-color: rgba(56, 189, 248, 0.2);
}

.user-text {
  display: flex;
  flex-direction: column;
}

.user-name {
  font-weight: 600;
  color: #f1f5f9;
}

.user-email {
  font-size: 0.75rem;
  color: #94a3b8;
}

.pen-name-badge {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  color: #e2e8f0;
}

.pen-icon {
  font-size: 0.875rem;
}

/* Status Pill */
.status-pill {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  padding: 0.25rem 0.625rem;
  border-radius: 9999px;
  font-size: 0.75rem;
  font-weight: 600;
}

.pill-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background-color: currentColor;
}

.btn-view-detail {
  display: inline-flex;
  align-items: center;
  gap: 0.25rem;
  padding: 0.375rem 0.75rem;
  background-color: #0f172a;
  border: 1px solid #334155;
  border-radius: 6px;
  color: #38bdf8;
  font-size: 0.8125rem;
  font-weight: 600;
  text-decoration: none;
  transition: all 0.2s;
}

.btn-view-detail:hover {
  background-color: #0284c7;
  color: #ffffff;
  border-color: #0284c7;
}

/* Pagination */
.table-pagination {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 1rem 1.25rem;
  background-color: #0f172a;
  border-top: 1px solid #334155;
  font-size: 0.875rem;
  color: #94a3b8;
  flex-wrap: wrap;
  gap: 0.75rem;
}

.pagination-buttons {
  display: flex;
  gap: 0.5rem;
}

.btn-page {
  padding: 0.375rem 0.875rem;
  background-color: #1e293b;
  border: 1px solid #334155;
  border-radius: 6px;
  color: #f1f5f9;
  font-size: 0.8125rem;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.2s;
}

.btn-page:hover:not(:disabled) {
  background-color: #334155;
}

.btn-page:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.text-muted {
  color: #64748b;
}

/* Spinner */
.spinner {
  width: 32px;
  height: 32px;
  border: 3px solid rgba(56, 189, 248, 0.2);
  border-top-color: #38bdf8;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
  margin-bottom: 0.75rem;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

/* Application status, version and quick actions */
.badge-pending {
  background-color: rgba(245, 158, 11, 0.2);
  color: #fbbf24;
}

.badge-approved {
  background-color: rgba(16, 185, 129, 0.2);
  color: #34d399;
}

.badge-rejected {
  background-color: rgba(239, 68, 68, 0.2);
  color: #f87171;
}

.badge-canceled {
  background-color: rgba(100, 116, 139, 0.2);
  color: #94a3b8;
}

.version-tag {
  background-color: #334155;
  color: #94a3b8;
  padding: 2px 6px;
  border-radius: 4px;
  font-size: 11px;
}

.row-actions {
  display: flex;
  white-space: nowrap;
  justify-content: flex-end;
  gap: 6px;
}

.btn-action {
  padding: 0.375rem 0.75rem;
  border-radius: 6px;
  font-size: 0.8125rem;
  font-weight: 600;
  cursor: pointer;
  border: 1px solid transparent;
  transition: all 0.2s;
}

.btn-approve {
  background-color: rgba(16, 185, 129, 0.15);
  border-color: rgba(16, 185, 129, 0.4);
  color: #34d399;
}

.btn-approve:hover {
  background-color: #059669;
  color: #fff;
}

.btn-reject {
  background-color: rgba(239, 68, 68, 0.15);
  border-color: rgba(239, 68, 68, 0.4);
  color: #f87171;
}

.btn-reject:hover {
  background-color: #dc2626;
  color: #fff;
}

.spinner-sm {
  display: inline-block;
  width: 14px;
  height: 14px;
  border: 2px solid rgba(255, 255, 255, 0.3);
  border-top-color: #fff;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
  margin-right: 6px;
  vertical-align: middle;
}

.page-indicator {
  font-size: 12px;
  color: #94a3b8;
}

/* Buttons */
.btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 6px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  border: 1px solid transparent;
}

.btn-outline {
  background-color: transparent;
  border-color: #334155;
  color: #cbd5e1;
}

.btn-success {
  background-color: #059669;
  color: #fff;
}

.btn-danger {
  background-color: #dc2626;
  color: #fff;
}

/* Alerts */
.alert {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 16px;
  border-radius: 6px;
  font-size: 13px;
}

.alert-success {
  background-color: rgba(16, 185, 129, 0.15);
  border: 1px solid rgba(16, 185, 129, 0.4);
  color: #34d399;
}

.alert-danger {
  background-color: rgba(239, 68, 68, 0.15);
  border: 1px solid rgba(239, 68, 68, 0.4);
  color: #f87171;
}

.alert-close {
  margin-left: auto;
  background: transparent;
  border: none;
  color: inherit;
  cursor: pointer;
}

/* Modals */
.modal-backdrop {
  position: fixed;
  top: 0;
  left: 0;
  width: 100vw;
  height: 100vh;
  background-color: rgba(0, 0, 0, 0.7);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1000;
  padding: 16px;
}

.modal-card {
  background-color: #1e293b;
  border: 1px solid #334155;
  border-radius: 8px;
  width: 100%;
  max-width: 480px;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.5);
}

.modal-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  border-bottom: 1px solid #334155;
}

.modal-title {
  font-size: 16px;
  font-weight: 600;
  color: #f1f5f9;
  margin: 0;
}

.modal-close {
  background: transparent;
  border: none;
  color: #94a3b8;
  cursor: pointer;
}

.modal-body {
  padding: 20px;
  font-size: 14px;
  color: #cbd5e1;
}

.info-callout {
  background-color: rgba(56, 189, 248, 0.1);
  border-left: 3px solid #38bdf8;
  padding: 10px 12px;
  border-radius: 0 4px 4px 0;
  margin-top: 12px;
  font-size: 12px;
  color: #38bdf8;
}

.form-control {
  width: 100%;
  padding: 10px;
  background-color: #0f172a;
  border: 1px solid #334155;
  border-radius: 6px;
  color: #f1f5f9;
  font-size: 13px;
  box-sizing: border-box;
  resize: vertical;
}

.error-text {
  color: #f87171;
  font-size: 12px;
  margin: 6px 0 0;
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding: 14px 20px;
  border-top: 1px solid #334155;
}
</style>
