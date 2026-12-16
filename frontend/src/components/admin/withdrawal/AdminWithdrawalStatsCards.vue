<script setup lang="ts">
import type { AdminWithdrawalStats } from '@/types/adminWithdrawal'
import { formatVnd } from '@/utils/withdrawal'

defineProps<{
  stats: AdminWithdrawalStats | null
  isLoading: boolean
  error: string | null
}>()

const emit = defineEmits<{
  (e: 'retry'): void
}>()
</script>

<template>
  <section class="admin-withdrawal-stats-section" aria-label="Thống kê yêu cầu rút tiền người sáng tác">
    <div v-if="error" class="stats-error-banner" role="alert">
      <div class="error-left">
        <span aria-hidden="true"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span>{{ error }}</span>
      </div>
      <button type="button" class="btn-retry" @click="emit('retry')">Thử lại</button>
    </div>

    <div v-if="isLoading && !stats && !error" class="stats-grid" aria-busy="true">
      <div v-for="n in 8" :key="n" class="stat-card is-skeleton">
        <div class="sk-line sk-label"></div>
        <div class="sk-line sk-value"></div>
        <div class="sk-line sk-sub"></div>
      </div>
    </div>

    <div v-else-if="stats" class="stats-grid">
      <!-- 1. Tổng số yêu cầu -->
      <article class="stat-card">
        <span class="stat-label">Tổng số yêu cầu</span>
        <strong class="stat-value text-light">{{ stats.total_requests.toLocaleString('vi-VN') }}</strong>
        <span class="stat-sub">
          Đã hủy bởi người sáng tác: {{ stats.cancelled_count.toLocaleString('vi-VN') }}
        </span>
      </article>

      <!-- 2. Chờ tiếp nhận (pending) -->
      <article class="stat-card highlight-amber">
        <span class="stat-label">Chờ tiếp nhận</span>
        <strong class="stat-value text-amber">{{ stats.pending_count.toLocaleString('vi-VN') }}</strong>
        <span class="stat-sub">{{ formatVnd(stats.pending_amount_vnd) }} đang chờ duyệt</span>
      </article>

      <!-- 3. Đang xử lý (processing) -->
      <article class="stat-card">
        <span class="stat-label">Đang xử lý</span>
        <strong class="stat-value text-primary">{{ stats.processing_count.toLocaleString('vi-VN') }}</strong>
        <span class="stat-sub">{{ formatVnd(stats.processing_amount_vnd) }} đang chuyển khoản</span>
      </article>

      <!-- 4. Đã thanh toán (paid) -->
      <article class="stat-card">
        <span class="stat-label">Đã thanh toán</span>
        <strong class="stat-value text-success">{{ stats.paid_count.toLocaleString('vi-VN') }}</strong>
        <span class="stat-sub">Đã xác nhận tất toán</span>
      </article>

      <!-- 5. Bị từ chối (rejected) -->
      <article class="stat-card">
        <span class="stat-label">Bị từ chối</span>
        <strong class="stat-value text-danger">{{ stats.rejected_count.toLocaleString('vi-VN') }}</strong>
        <span class="stat-sub">Đã hoàn trả Coin giữ chỗ</span>
      </article>

      <!-- 6. Thất bại (failed) -->
      <article class="stat-card">
        <span class="stat-label">Thất bại</span>
        <strong class="stat-value text-danger">{{ stats.failed_count.toLocaleString('vi-VN') }}</strong>
        <span class="stat-sub">Lỗi giao dịch NH · đã hoàn Coin</span>
      </article>

      <!-- 7. Tổng giá trị yêu cầu -->
      <article class="stat-card highlight-gold">
        <span class="stat-label">Tổng giá trị yêu cầu</span>
        <strong class="stat-value text-gold">{{ formatVnd(stats.total_requested_amount_vnd) }}</strong>
        <span class="stat-sub">Tổng mệnh giá tất cả yêu cầu</span>
      </article>

      <!-- 8. Tổng tiền đã thanh toán -->
      <article class="stat-card highlight-paid">
        <span class="stat-label">Tổng tiền đã thanh toán</span>
        <strong class="stat-value text-success">{{ formatVnd(stats.paid_amount_vnd) }}</strong>
        <span class="stat-sub">Thực chi thành công cho người sáng tác</span>
      </article>
    </div>
  </section>
</template>

<style scoped>
.admin-withdrawal-stats-section {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.stats-error-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-md);
  padding: 12px 16px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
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
  white-space: nowrap;
  transition: all var(--transition-fast);
}

.btn-retry:hover {
  background-color: rgba(239, 68, 68, 0.2);
}

.stats-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: var(--spacing-md);
}

.stat-card {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-md) var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: 6px;
  transition: border-color var(--transition-fast), transform var(--transition-fast);
}

.stat-card:hover {
  border-color: var(--color-border-subtle);
}

.stat-card.highlight-amber {
  border-color: rgba(245, 158, 11, 0.4);
  background: linear-gradient(160deg, rgba(245, 158, 11, 0.1), var(--color-bg-card) 68%);
}

.stat-card.highlight-gold {
  border-color: rgba(251, 191, 36, 0.35);
  background: linear-gradient(160deg, rgba(245, 158, 11, 0.08), var(--color-bg-card) 70%);
}

.stat-card.highlight-paid {
  border-color: rgba(16, 185, 129, 0.35);
  background: linear-gradient(160deg, rgba(16, 185, 129, 0.08), var(--color-bg-card) 70%);
}

.stat-label {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-secondary);
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

.stat-value {
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-bold);
  line-height: var(--line-height-tight);
  word-break: break-word;
}

.stat-sub {
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
}

.text-light {
  color: var(--color-text-primary);
}

.text-amber {
  color: #fbbf24;
}

.text-gold {
  color: var(--color-warning);
}

.text-primary {
  color: var(--color-primary);
}

.text-success {
  color: var(--color-success);
}

.text-danger {
  color: #f87171;
}

.stat-card.is-skeleton {
  gap: 10px;
}

.sk-line {
  border-radius: var(--radius-xs);
  background-color: var(--color-bg-elevated);
  animation: sk-pulse 1.4s ease-in-out infinite;
}

.sk-label {
  width: 58%;
  height: 12px;
}

.sk-value {
  width: 72%;
  height: 24px;
}

.sk-sub {
  width: 65%;
  height: 11px;
}

@keyframes sk-pulse {
  0%,
  100% {
    opacity: 0.55;
  }
  50% {
    opacity: 0.95;
  }
}

@media (max-width: 1200px) {
  .stats-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .stats-grid {
    grid-template-columns: 1fr;
  }

  .stats-error-banner {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>
