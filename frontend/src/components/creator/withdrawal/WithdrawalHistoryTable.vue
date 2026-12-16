<script setup lang="ts">
import WithdrawalStatusBadge from './WithdrawalStatusBadge.vue'
import { formatCoin, formatDateTime, formatVnd } from '@/utils/withdrawal'
import type {
  CreatorWithdrawalSummary,
  WithdrawalPaginationMeta,
  WithdrawalStatus,
} from '@/types/withdrawal'

defineProps<{
  items: CreatorWithdrawalSummary[]
  meta: WithdrawalPaginationMeta | null
  activeStatus: WithdrawalStatus | 'all'
  isLoading: boolean
  error: string | null
}>()

const emit = defineEmits<{
  (e: 'change-status', status: WithdrawalStatus | 'all'): void
  (e: 'change-page', page: number): void
  (e: 'select-item', item: CreatorWithdrawalSummary): void
  (e: 'retry'): void
}>()

const STATUS_FILTERS: Array<{ value: WithdrawalStatus | 'all'; label: string }> = [
  { value: 'all', label: 'Tất cả' },
  { value: 'pending', label: 'Chờ tiếp nhận' },
  { value: 'processing', label: 'Đang xử lý' },
  { value: 'paid', label: 'Đã thanh toán' },
  { value: 'rejected', label: 'Bị từ chối' },
  { value: 'cancelled', label: 'Đã hủy' },
  { value: 'failed', label: 'Thất bại' },
]
</script>

<template>
  <section class="history-section" aria-label="Lịch sử yêu cầu rút tiền">
    <div class="history-header">
      <div>
        <h2 class="section-title">Lịch sử yêu cầu rút tiền</h2>
        <p class="section-subtitle">
          Theo dõi trạng thái xử lý và chi tiết từng giao dịch rút tiền của bạn.
        </p>
      </div>
      <div class="filter-tabs" role="tablist" aria-label="Lọc theo trạng thái">
        <button
          v-for="filter in STATUS_FILTERS"
          :key="filter.value"
          type="button"
          role="tab"
          :aria-selected="activeStatus === filter.value"
          class="filter-tab"
          :class="{ active: activeStatus === filter.value }"
          @click="emit('change-status', filter.value)"
        >
          {{ filter.label }}
        </button>
      </div>
    </div>

    <!-- Error state -->
    <div v-if="error" class="alert-error" role="alert">
      <span><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ error }}</span>
      <button type="button" class="btn-retry" @click="emit('retry')">Thử lại</button>
    </div>

    <!-- Loading state -->
    <div v-if="isLoading && items.length === 0" class="loading-box">
      Đang tải lịch sử yêu cầu rút tiền...
    </div>

    <!-- Empty state -->
    <div v-else-if="!error && items.length === 0" class="empty-box">
      <div class="empty-icon" aria-hidden="true"><i class="fa-solid fa-file-lines" aria-hidden="true"></i></div>
      <p class="empty-title">Chưa có yêu cầu rút tiền nào</p>
      <p class="empty-desc">
        <template v-if="activeStatus === 'all'">
          Khi bạn gửi yêu cầu rút tiền, toàn bộ lịch sử và tiến trình xử lý sẽ hiển thị tại đây.
        </template>
        <template v-else>
          Không có yêu cầu nào ở trạng thái đã chọn.
        </template>
      </p>
    </div>

    <!-- Desktop/Tablet Table -->
    <div v-else-if="items.length > 0" class="table-wrapper">
      <table class="withdrawal-table">
        <thead>
          <tr>
            <th>Mã yêu cầu</th>
            <th>Ngày tạo</th>
            <th>Số tiền</th>
            <th>Số Coin</th>
            <th>Tài khoản nhận</th>
            <th>Trạng thái</th>
            <th class="col-actions">Thao tác</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in items" :key="item.id">
            <td>
              <code class="code-badge">{{ item.withdrawal_code }}</code>
            </td>
            <td class="text-secondary">{{ formatDateTime(item.created_at) }}</td>
            <td>
              <strong class="amount-vnd">{{ formatVnd(item.amount_vnd) }}</strong>
            </td>
            <td>
              <span class="amount-coin">{{ formatCoin(item.amount_coin) }} Coin</span>
            </td>
            <td>
              <div class="bank-cell">
                <span class="bank-title">{{ item.bank_name }}</span>
                <code class="masked-acc">{{ item.account_number_masked }}</code>
              </div>
            </td>
            <td>
              <WithdrawalStatusBadge :status="item.status" />
            </td>
            <td class="col-actions">
              <button
                type="button"
                class="btn-detail"
                @click="emit('select-item', item)"
              >
                Xem chi tiết
              </button>
            </td>
          </tr>
        </tbody>
      </table>

      <!-- Mobile Card View -->
      <div class="mobile-cards">
        <article v-for="item in items" :key="`m-${item.id}`" class="mobile-item-card">
          <div class="mobile-card-top">
            <code class="code-badge">{{ item.withdrawal_code }}</code>
            <WithdrawalStatusBadge :status="item.status" />
          </div>
          <div class="mobile-card-grid">
            <div>
              <span class="m-label">Số tiền</span>
              <strong class="amount-vnd">{{ formatVnd(item.amount_vnd) }}</strong>
            </div>
            <div>
              <span class="m-label">Số Coin</span>
              <span class="amount-coin">{{ formatCoin(item.amount_coin) }} Coin</span>
            </div>
            <div>
              <span class="m-label">Tài khoản nhận</span>
              <span>{{ item.bank_name }} ({{ item.account_number_masked }})</span>
            </div>
            <div>
              <span class="m-label">Ngày tạo</span>
              <span class="text-secondary">{{ formatDateTime(item.created_at) }}</span>
            </div>
          </div>
          <button
            type="button"
            class="btn-detail btn-detail-full"
            @click="emit('select-item', item)"
          >
            Xem chi tiết
          </button>
        </article>
      </div>
    </div>

    <!-- Pagination -->
    <div v-if="meta && meta.last_page > 1" class="pagination-bar">
      <span class="pagination-info">
        Trang {{ meta.current_page }} / {{ meta.last_page }} · Tổng {{ meta.total }} yêu cầu
      </span>
      <div class="pagination-actions">
        <button
          type="button"
          class="btn-page"
          :disabled="meta.current_page <= 1 || isLoading"
          @click="emit('change-page', meta.current_page - 1)"
        >
          <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Trước
        </button>
        <button
          type="button"
          class="btn-page"
          :disabled="meta.current_page >= meta.last_page || isLoading"
          @click="emit('change-page', meta.current_page + 1)"
        >
          Sau <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
        </button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.history-section {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.history-header {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.section-title {
  margin: 0 0 4px;
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-primary);
}

.section-subtitle {
  margin: 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.filter-tabs {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.filter-tab {
  padding: 6px 12px;
  border-radius: var(--radius-full);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-surface);
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-medium);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.filter-tab:hover {
  color: var(--color-text-primary);
  border-color: var(--color-primary);
}

.filter-tab.active {
  background-color: var(--color-primary-soft);
  border-color: var(--color-primary);
  color: var(--color-primary);
  font-weight: var(--font-weight-semibold);
}

.alert-error {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  padding: 12px 14px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
  font-size: var(--font-size-sm);
}

.btn-retry {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid currentColor;
  background: transparent;
  color: inherit;
  font-size: var(--font-size-xs);
  cursor: pointer;
}

.loading-box,
.empty-box {
  background-color: var(--color-bg-surface);
  border: 1px dashed var(--color-border-subtle);
  border-radius: var(--radius-md);
  padding: var(--spacing-xl) var(--spacing-md);
  text-align: center;
  color: var(--color-text-secondary);
}

.empty-icon {
  font-size: 30px;
  margin-bottom: 6px;
}

.empty-title {
  margin: 0 0 4px;
  color: var(--color-text-primary);
  font-weight: var(--font-weight-semibold);
}

.empty-desc {
  margin: 0;
  font-size: var(--font-size-sm);
}

.table-wrapper {
  overflow-x: auto;
}

.withdrawal-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-sm);
}

.withdrawal-table th {
  text-align: left;
  padding: 10px 12px;
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  text-transform: uppercase;
  border-bottom: 1px solid var(--color-border);
  white-space: nowrap;
}

.withdrawal-table td {
  padding: 12px;
  border-bottom: 1px solid var(--color-border);
  color: var(--color-text-primary);
  vertical-align: middle;
}

.withdrawal-table tbody tr:hover {
  background-color: var(--color-bg-card-hover);
}

.col-actions {
  text-align: right;
}

.code-badge {
  font-family: var(--font-family-mono);
  font-size: var(--font-size-xs);
  padding: 3px 8px;
  border-radius: var(--radius-xs);
  background-color: var(--color-bg-elevated);
  color: var(--color-primary);
}

.amount-vnd {
  color: var(--color-text-primary);
}

.amount-coin {
  color: var(--color-warning);
  font-weight: var(--font-weight-semibold);
  white-space: nowrap;
}

.text-secondary {
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  white-space: nowrap;
}

.bank-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.bank-title {
  font-size: var(--font-size-xs);
  color: var(--color-text-primary);
}

.masked-acc {
  font-family: var(--font-family-mono);
  font-size: 11px;
  color: var(--color-text-secondary);
}

.btn-detail {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-primary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.btn-detail:hover {
  border-color: var(--color-primary);
  background-color: var(--color-primary-soft);
}

.mobile-cards {
  display: none;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.mobile-item-card {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.mobile-card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.mobile-card-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
  font-size: var(--font-size-xs);
}

.m-label {
  display: block;
  color: var(--color-text-secondary);
  margin-bottom: 2px;
}

.btn-detail-full {
  width: 100%;
  padding: 8px 12px;
}

.pagination-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  flex-wrap: wrap;
  padding-top: var(--spacing-xs);
}

.pagination-info {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.pagination-actions {
  display: flex;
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
}

.btn-page:hover:not(:disabled) {
  border-color: var(--color-primary);
  color: var(--color-primary);
}

.btn-page:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

@media (max-width: 768px) {
  .withdrawal-table {
    display: none;
  }

  .mobile-cards {
    display: flex;
  }
}
</style>
