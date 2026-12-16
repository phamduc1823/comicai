<script setup lang="ts">
import WithdrawalStatusBadge from '@/components/creator/withdrawal/WithdrawalStatusBadge.vue'
import type { AdminWithdrawalSummary } from '@/types/adminWithdrawal'
import type {
  WithdrawalPaginationMeta,
  WithdrawalStatus,
} from '@/types/withdrawal'
import { formatCoin, formatDateTime, formatVnd } from '@/utils/withdrawal'

defineProps<{
  items: AdminWithdrawalSummary[]
  meta: WithdrawalPaginationMeta | null
  isLoading: boolean
  error: string | null
  searchQuery: string
  statusFilter: WithdrawalStatus | 'all'
  startDate: string
  endDate: string
}>()

const emit = defineEmits<{
  (e: 'update:searchQuery', value: string): void
  (e: 'update:statusFilter', value: WithdrawalStatus | 'all'): void
  (e: 'update:startDate', value: string): void
  (e: 'update:endDate', value: string): void
  (e: 'applyFilters'): void
  (e: 'resetFilters'): void
  (e: 'changePage', page: number): void
  (e: 'selectDetail', id: number): void
  (e: 'retry'): void
}>()

const statusOptions: Array<{ value: WithdrawalStatus | 'all'; label: string }> = [
  { value: 'all', label: 'Tất cả' },
  { value: 'pending', label: 'Chờ tiếp nhận' },
  { value: 'processing', label: 'Đang xử lý' },
  { value: 'paid', label: 'Đã thanh toán' },
  { value: 'rejected', label: 'Bị từ chối' },
  { value: 'failed', label: 'Thất bại' },
  { value: 'cancelled', label: 'Đã hủy' },
]

function selectQuickStatus(status: WithdrawalStatus | 'all') {
  emit('update:statusFilter', status)
  emit('applyFilters')
}
</script>

<template>
  <section class="admin-withdrawal-list-section" aria-label="Danh sách yêu cầu rút tiền người sáng tác">
    <!-- Filter & Search Card -->
    <div class="filters-card">
      <div class="filters-row">
        <div class="filter-field search-field">
          <label class="filter-label" for="admin-withdrawal-search">Tìm kiếm</label>
          <div class="search-input-wrap">
            <span class="search-icon" aria-hidden="true"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span>
            <input
              id="admin-withdrawal-search"
              type="text"
              class="form-input with-icon"
              :value="searchQuery"
              placeholder="Mã yêu cầu (#WR...), tên hoặc email người sáng tác..."
              @input="emit('update:searchQuery', ($event.target as HTMLInputElement).value)"
              @keyup.enter="emit('applyFilters')"
            />
          </div>
        </div>

        <div class="filter-field">
          <label class="filter-label" for="admin-withdrawal-status">Trạng thái</label>
          <select
            id="admin-withdrawal-status"
            class="form-select"
            :value="statusFilter"
            @change="
              emit('update:statusFilter', ($event.target as HTMLSelectElement).value as WithdrawalStatus | 'all');
              emit('applyFilters')
            "
          >
            <option v-for="opt in statusOptions" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </option>
          </select>
        </div>

        <div class="filter-field">
          <label class="filter-label" for="admin-withdrawal-start-date">Từ ngày</label>
          <input
            id="admin-withdrawal-start-date"
            type="date"
            class="form-input date-input"
            :value="startDate"
            @input="emit('update:startDate', ($event.target as HTMLInputElement).value)"
          />
        </div>

        <div class="filter-field">
          <label class="filter-label" for="admin-withdrawal-end-date">Đến ngày</label>
          <input
            id="admin-withdrawal-end-date"
            type="date"
            class="form-input date-input"
            :value="endDate"
            @input="emit('update:endDate', ($event.target as HTMLInputElement).value)"
          />
        </div>

        <div class="filter-actions">
          <button
            type="button"
            class="btn-apply-amber"
            :disabled="isLoading"
            @click="emit('applyFilters')"
          >
            Lọc yêu cầu
          </button>
          <button
            type="button"
            class="btn-reset"
            :disabled="isLoading"
            @click="emit('resetFilters')"
          >
            Đặt lại
          </button>
        </div>
      </div>

      <div class="status-pills-row" role="tablist" aria-label="Lọc nhanh trạng thái yêu cầu rút tiền">
        <button
          v-for="opt in statusOptions"
          :key="opt.value"
          type="button"
          role="tab"
          :aria-selected="statusFilter === opt.value"
          class="status-pill"
          :class="{ active: statusFilter === opt.value }"
          @click="selectQuickStatus(opt.value)"
        >
          {{ opt.label }}
        </button>
      </div>
    </div>

    <!-- Table Card -->
    <div class="table-card">
      <div v-if="error" class="table-error-banner" role="alert">
        <div class="error-left">
          <span aria-hidden="true"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
          <span>{{ error }}</span>
        </div>
        <button type="button" class="btn-retry" @click="emit('retry')">Thử lại</button>
      </div>

      <!-- Loading State (when no cached rows) -->
      <div v-if="isLoading && items.length === 0" class="table-skeleton" aria-busy="true">
        <div v-for="i in 5" :key="i" class="skeleton-row"></div>
      </div>

      <!-- Empty State -->
      <div v-else-if="!error && items.length === 0" class="empty-state">
        <div class="empty-icon" aria-hidden="true"><i class="fa-solid fa-building-columns" aria-hidden="true"></i></div>
        <h3 class="empty-title">Không tìm thấy yêu cầu rút tiền</h3>
        <p class="empty-desc">
          Hiện chưa có yêu cầu rút tiền nào khớp với bộ lọc đang chọn.
        </p>
      </div>

      <!-- Data Table (Desktop) + Card List (Mobile) -->
      <template v-else-if="items.length > 0">
        <div class="desktop-table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Mã yêu cầu</th>
                <th>Người sáng tác</th>
                <th>Số tiền VNĐ</th>
                <th>Coin giữ chỗ</th>
                <th>Ngân hàng nhận tiền</th>
                <th>Thời gian gửi</th>
                <th>Trạng thái</th>
                <th class="text-right">Thao tác</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in items" :key="item.id">
                <td>
                  <span class="code-text">#{{ item.withdrawal_code }}</span>
                </td>
                <td>
                  <div class="creator-cell">
                    <strong class="creator-name">
                      {{ item.creator?.name || `Người sáng tác #${item.creator_id}` }}
                    </strong>
                    <span class="creator-sub">
                      {{ item.creator?.email || `ID: ${item.creator_id}` }}
                    </span>
                  </div>
                </td>
                <td>
                  <div class="amount-cell">
                    <strong class="vnd-amount">{{ formatVnd(item.amount_vnd) }}</strong>
                    <span v-if="item.fee_vnd > 0" class="amount-sub">
                      Thực nhận: {{ formatVnd(item.net_amount_vnd) }}
                    </span>
                  </div>
                </td>
                <td>
                  <span class="coin-pill"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ formatCoin(item.amount_coin) }} Coin</span>
                </td>
                <td>
                  <div class="bank-cell">
                    <div class="bank-top">
                      <strong class="bank-name">{{ item.bank_name }}</strong>
                      <span v-if="item.has_qr_image" class="qr-tag" title="Có đính kèm ảnh QR">
                        QR
                      </span>
                    </div>
                    <span class="bank-holder">{{ item.account_holder_name }}</span>
                    <span class="bank-masked">{{ item.account_number_masked }}</span>
                  </div>
                </td>
                <td>
                  <div class="time-cell">
                    <span>{{ formatDateTime(item.created_at) }}</span>
                    <span v-if="item.paid_at" class="time-sub text-success">
                      Chi trả: {{ formatDateTime(item.paid_at) }}
                    </span>
                    <span v-else-if="item.processed_at" class="time-sub text-primary">
                      Tiếp nhận: {{ formatDateTime(item.processed_at) }}
                    </span>
                  </div>
                </td>
                <td>
                  <WithdrawalStatusBadge :status="item.status" />
                </td>
                <td class="text-right">
                  <button
                    type="button"
                    class="btn-detail"
                    @click="emit('selectDetail', item.id)"
                  >
                    Xem chi tiết
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Mobile Cards -->
        <div class="mobile-cards-list">
          <article v-for="item in items" :key="item.id" class="mobile-card">
            <div class="mobile-card-header">
              <span class="code-text">#{{ item.withdrawal_code }}</span>
              <WithdrawalStatusBadge :status="item.status" />
            </div>

            <div class="mobile-card-row">
              <span class="m-label">Người sáng tác:</span>
              <div class="m-value-right">
                <strong>{{ item.creator?.name || `Người sáng tác #${item.creator_id}` }}</strong>
                <small v-if="item.creator?.email">{{ item.creator.email }}</small>
              </div>
            </div>

            <div class="mobile-card-row">
              <span class="m-label">Số tiền rút:</span>
              <strong class="vnd-amount">{{ formatVnd(item.amount_vnd) }}</strong>
            </div>

            <div class="mobile-card-row">
              <span class="m-label">Coin tương ứng:</span>
              <span class="coin-pill"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ formatCoin(item.amount_coin) }} Coin</span>
            </div>

            <div class="mobile-card-row">
              <span class="m-label">Ngân hàng:</span>
              <div class="m-value-right">
                <strong>{{ item.bank_name }}</strong>
                <small>{{ item.account_holder_name }} · {{ item.account_number_masked }}</small>
              </div>
            </div>

            <div class="mobile-card-row">
              <span class="m-label">Thời gian gửi:</span>
              <span>{{ formatDateTime(item.created_at) }}</span>
            </div>

            <div class="mobile-card-footer">
              <button
                type="button"
                class="btn-detail full-width"
                @click="emit('selectDetail', item.id)"
              >
                Xem chi tiết & Xử lý
              </button>
            </div>
          </article>
        </div>

        <!-- Pagination Bar -->
        <div v-if="meta && meta.last_page > 1" class="pagination-bar">
          <span class="pagination-info">
            Trang <strong>{{ meta.current_page }}</strong> / {{ meta.last_page }}
            (Tổng {{ meta.total.toLocaleString('vi-VN') }} yêu cầu)
          </span>
          <div class="pagination-controls">
            <button
              type="button"
              class="btn-page"
              :disabled="meta.current_page <= 1 || isLoading"
              @click="emit('changePage', meta.current_page - 1)"
            >
              <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Trước
            </button>
            <button
              type="button"
              class="btn-page"
              :disabled="meta.current_page >= meta.last_page || isLoading"
              @click="emit('changePage', meta.current_page + 1)"
            >
              Sau <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
          </div>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.admin-withdrawal-list-section {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.filters-card {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-md) var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.filters-row {
  display: flex;
  align-items: flex-end;
  flex-wrap: wrap;
  gap: var(--spacing-md);
}

.filter-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.search-field {
  flex: 1;
  min-width: 240px;
}

.filter-label {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-secondary);
}

.search-input-wrap {
  position: relative;
  display: flex;
  align-items: center;
}

.search-icon {
  position: absolute;
  left: 10px;
  font-size: 13px;
  pointer-events: none;
}

.form-input,
.form-select {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-md);
  color: var(--color-text-primary);
  font-size: var(--font-size-sm);
  padding: 8px 12px;
  transition: border-color var(--transition-fast), box-shadow var(--transition-fast);
}

.form-input.with-icon {
  padding-left: 32px;
  width: 100%;
}

.date-input {
  min-width: 145px;
}

.form-input:focus,
.form-select:focus {
  outline: none;
  border-color: var(--color-warning);
  box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.2);
}

.filter-actions {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
}

.btn-apply-amber {
  padding: 8px 16px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(245, 158, 11, 0.45);
  background-color: var(--color-warning);
  color: var(--color-text-inverse);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.btn-apply-amber:hover:not(:disabled) {
  background-color: #fbbf24;
}

.btn-reset {
  padding: 8px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background-color: transparent;
  color: var(--color-text-secondary);
  font-size: var(--font-size-sm);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.btn-reset:hover:not(:disabled) {
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
}

.btn-apply-amber:disabled,
.btn-reset:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.status-pills-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding-top: var(--spacing-xs);
  border-top: 1px solid var(--color-border);
}

.status-pill {
  padding: 5px 12px;
  border-radius: var(--radius-full);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-surface);
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-medium);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.status-pill:hover {
  border-color: rgba(245, 158, 11, 0.4);
  color: var(--color-text-primary);
}

.status-pill.active {
  background-color: var(--color-warning-soft);
  border-color: rgba(245, 158, 11, 0.55);
  color: #fbbf24;
  font-weight: var(--font-weight-semibold);
}

.table-card {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  overflow: hidden;
}

.table-error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-md);
  padding: 12px 16px;
  background-color: var(--color-danger-soft);
  border-bottom: 1px solid rgba(239, 68, 68, 0.35);
  color: #fca5a5;
  font-size: var(--font-size-sm);
}

.error-left {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
}

.btn-retry {
  padding: 6px 14px;
  border-radius: var(--radius-sm);
  border: 1px solid rgba(239, 68, 68, 0.45);
  background-color: rgba(15, 23, 42, 0.65);
  color: var(--color-text-primary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.table-skeleton {
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.skeleton-row {
  height: 54px;
  border-radius: var(--radius-md);
  background-color: var(--color-bg-elevated);
  animation: pulse 1.4s ease-in-out infinite;
}

@keyframes pulse {
  0%,
  100% {
    opacity: 0.5;
  }
  50% {
    opacity: 0.9;
  }
}

.empty-state {
  padding: var(--spacing-2xl) var(--spacing-lg);
  text-align: center;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}

.empty-icon {
  font-size: 36px;
  line-height: 1;
}

.empty-title {
  margin: 0;
  font-size: var(--font-size-lg);
  color: var(--color-text-primary);
}

.empty-desc {
  margin: 0;
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
}

.desktop-table-wrap {
  overflow-x: auto;
}

.data-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-sm);
}

.data-table th {
  background-color: var(--color-bg-surface);
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-bold);
  text-transform: uppercase;
  letter-spacing: 0.04em;
  padding: 12px 16px;
  text-align: left;
  border-bottom: 1px solid var(--color-border);
  white-space: nowrap;
}

.data-table td {
  padding: 14px 16px;
  border-bottom: 1px solid var(--color-border);
  vertical-align: middle;
}

.data-table tbody tr:hover {
  background-color: var(--color-bg-card-hover);
}

.text-right {
  text-align: right;
}

.code-text {
  font-family: var(--font-family-mono);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-bold);
  color: #fbbf24;
  background-color: rgba(245, 158, 11, 0.12);
  border: 1px solid rgba(245, 158, 11, 0.3);
  padding: 3px 8px;
  border-radius: var(--radius-xs);
  white-space: nowrap;
}

.creator-cell,
.amount-cell,
.bank-cell,
.time-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.creator-name {
  color: var(--color-text-primary);
  font-weight: var(--font-weight-semibold);
}

.creator-sub,
.amount-sub,
.time-sub {
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
}

.text-success {
  color: var(--color-success);
}

.text-primary {
  color: var(--color-primary);
}

.vnd-amount {
  color: var(--color-text-primary);
  font-weight: var(--font-weight-bold);
  white-space: nowrap;
}

.coin-pill {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px 9px;
  border-radius: var(--radius-full);
  background-color: var(--color-warning-soft);
  color: #fbbf24;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-bold);
  white-space: nowrap;
}

.bank-top {
  display: flex;
  align-items: center;
  gap: 6px;
}

.bank-name {
  color: var(--color-text-primary);
  font-weight: var(--font-weight-semibold);
}

.qr-tag {
  font-size: 10px;
  font-weight: var(--font-weight-bold);
  padding: 1px 6px;
  border-radius: var(--radius-xs);
  background-color: var(--color-primary-soft);
  color: var(--color-primary);
  border: 1px solid rgba(56, 189, 248, 0.3);
}

.bank-holder {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.bank-masked {
  font-family: var(--font-family-mono);
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
}

.btn-detail {
  padding: 6px 12px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(245, 158, 11, 0.4);
  background-color: rgba(245, 158, 11, 0.12);
  color: #fbbf24;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
  white-space: nowrap;
  transition: all var(--transition-fast);
}

.btn-detail:hover {
  background-color: rgba(245, 158, 11, 0.24);
  color: #fff;
}

.btn-detail.full-width {
  width: 100%;
  padding: 9px 14px;
}

.mobile-cards-list {
  display: none;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding: var(--spacing-md);
}

.mobile-card {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.mobile-card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  padding-bottom: 8px;
  border-bottom: 1px solid var(--color-border);
}

.mobile-card-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-sm);
  font-size: var(--font-size-sm);
}

.m-label {
  color: var(--color-text-muted);
  font-size: var(--font-size-xs);
}

.m-value-right {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  text-align: right;
  gap: 2px;
}

.m-value-right small {
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
}

.mobile-card-footer {
  padding-top: 6px;
}

.pagination-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-md);
  padding: 12px 16px;
  border-top: 1px solid var(--color-border);
  background-color: var(--color-bg-surface);
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.pagination-controls {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn-page {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: var(--font-size-xs);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.btn-page:hover:not(:disabled) {
  border-color: var(--color-warning);
  color: #fbbf24;
}

.btn-page:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

@media (max-width: 960px) {
  .desktop-table-wrap {
    display: none;
  }

  .mobile-cards-list {
    display: flex;
  }

  .filters-row {
    flex-direction: column;
    align-items: stretch;
  }

  .filter-actions {
    width: 100%;
  }

  .btn-apply-amber,
  .btn-reset {
    flex: 1;
  }

  .pagination-bar {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>
