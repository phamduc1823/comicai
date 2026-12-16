<script setup lang="ts">
import { computed } from 'vue'
import type { CreatorWithdrawalBalance } from '@/types/withdrawal'
import { formatCoin, formatVnd } from '@/utils/withdrawal'

const props = defineProps<{
  balance: CreatorWithdrawalBalance | null
  isLoading: boolean
  error: string | null
}>()

const emit = defineEmits<{
  (e: 'retry'): void
}>()

const pendingTotalCoins = computed(
  () => (props.balance?.pending_coins ?? 0) + (props.balance?.processing_coins ?? 0)
)
const pendingTotalVnd = computed(
  () => (props.balance?.pending_vnd ?? 0) + (props.balance?.processing_vnd ?? 0)
)
</script>

<template>
  <section class="balance-cards-section" aria-label="Tổng quan số dư ví và rút tiền">
    <div v-if="error" class="section-error-box" role="alert">
      <div class="error-content">
        <span aria-hidden="true"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span>{{ error }}</span>
      </div>
      <button type="button" class="btn-retry" :disabled="isLoading" @click="emit('retry')">
        {{ isLoading ? 'Đang thử lại...' : 'Thử lại' }}
      </button>
    </div>

    <div v-if="isLoading && !balance" class="cards-grid">
      <div v-for="i in 5" :key="i" class="metric-card skeleton-card">
        <div class="skeleton-line short"></div>
        <div class="skeleton-line tall"></div>
        <div class="skeleton-line medium"></div>
      </div>
    </div>

    <div v-else-if="balance" class="cards-grid">
      <!-- 1. Số dư có thể rút (withdrawable_balance) -->
      <article class="metric-card highlight-card">
        <div class="card-header">
          <span class="card-label">Coin có thể rút</span>
          <span class="card-badge coin-badge" aria-hidden="true"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
        </div>
        <div class="card-value coin-value">
          {{ formatCoin(balance?.withdrawable_balance_coins) }} <span class="unit">Coin</span>
        </div>
        <div class="card-subtext">
          Khả dụng: <strong class="text-primary">{{ formatVnd(balance?.eligible_vnd) }}</strong>
        </div>
      </article>

      <!-- 2. Tổng số dư ví hiện tại (wallet_balance) -->
      <article class="metric-card">
        <div class="card-header">
          <span class="card-label">Số dư ví hiện tại</span>
          <span class="card-badge" aria-hidden="true"><i class="fa-solid fa-wallet" aria-hidden="true"></i></span>
        </div>
        <div class="card-value">
          <span class="coin-accent">{{ formatCoin(balance?.wallet_balance_coins) }}</span>
          <span class="unit">Coin</span>
        </div>
        <div class="card-subtext">
          Bao gồm Coin nạp, thưởng &amp; doanh thu (không phải toàn bộ đều rút được)
        </div>
      </article>

      <!-- 3. Đang chờ / đang xử lý -->
      <article class="metric-card">
        <div class="card-header">
          <span class="card-label">Đang chờ xử lý</span>
          <span class="card-badge" aria-hidden="true"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span>
        </div>
        <div class="card-value">
          {{ formatCoin(pendingTotalCoins) }} <span class="unit">Coin</span>
        </div>
        <div class="card-subtext">
          Tương đương {{ formatVnd(pendingTotalVnd) }} đang giữ chỗ
        </div>
      </article>

      <!-- 4. Đã rút thành công -->
      <article class="metric-card">
        <div class="card-header">
          <span class="card-label">Đã rút thành công</span>
          <span class="card-badge success-badge" aria-hidden="true"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
        </div>
        <div class="card-value success-value">
          {{ formatVnd(balance?.total_paid_vnd) }}
        </div>
        <div class="card-subtext">
          Tổng {{ formatCoin(balance?.total_paid_coins) }} Coin đã chuyển khoản
        </div>
      </article>

      <!-- 5. Công nợ Creator (debt_balance) -->
      <article
        class="metric-card"
        :class="{ 'debt-alert-card': (balance?.debt_balance_coins ?? 0) > 0 }"
      >
        <div class="card-header">
          <span class="card-label">Công nợ người sáng tác</span>
          <span class="card-badge" aria-hidden="true"><i class="fa-solid fa-scale-balanced" aria-hidden="true"></i></span>
        </div>
        <div
          class="card-value"
          :class="{ 'danger-value': (balance?.debt_balance_coins ?? 0) > 0 }"
        >
          {{ formatCoin(balance?.debt_balance_coins) }} <span class="unit">Coin</span>
        </div>
        <div class="card-subtext">
          <template v-if="(balance?.debt_balance_coins ?? 0) > 0">
            Cần khấu trừ hết công nợ trước khi gửi yêu cầu rút tiền
          </template>
          <template v-else>
            Không có công nợ tồn đọng
          </template>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.balance-cards-section {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.section-error-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  padding: 14px 16px;
  border-radius: var(--radius-lg);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
  font-size: var(--font-size-sm);
  flex-wrap: wrap;
}

.error-content {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn-retry {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid currentColor;
  background: transparent;
  color: inherit;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.btn-retry:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.cards-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: var(--spacing-md);
}

.metric-card {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: 8px;
  transition: border-color var(--transition-fast), transform var(--transition-fast);
}

.metric-card:hover {
  border-color: var(--color-border-subtle);
}

.highlight-card {
  border-color: rgba(56, 189, 248, 0.4);
  box-shadow: var(--shadow-glow);
}

.debt-alert-card {
  border-color: rgba(239, 68, 68, 0.5);
  background-color: rgba(239, 68, 68, 0.06);
}

.card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.card-label {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-secondary);
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

.card-badge {
  width: 28px;
  height: 28px;
  border-radius: var(--radius-md);
  background-color: var(--color-bg-elevated);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 14px;
}

.coin-badge {
  background-color: var(--color-warning-soft);
}

.success-badge {
  background-color: var(--color-success-soft);
  color: var(--color-success);
  font-weight: var(--font-weight-bold);
}

.card-value {
  font-size: var(--font-size-xl);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
  line-height: var(--line-height-tight);
  word-break: break-word;
}

.coin-value,
.coin-accent {
  color: var(--color-warning);
}

.success-value {
  color: var(--color-success);
}

.danger-value {
  color: var(--color-danger);
}

.unit {
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-medium);
  color: var(--color-text-secondary);
}

.card-subtext {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
  line-height: 1.45;
}

.text-primary {
  color: var(--color-primary);
}

.skeleton-card {
  min-height: 118px;
}

.skeleton-line {
  background-color: var(--color-bg-elevated);
  border-radius: var(--radius-xs);
  animation: pulse 1.4s ease-in-out infinite;
}

.skeleton-line.short {
  height: 12px;
  width: 55%;
}

.skeleton-line.tall {
  height: 24px;
  width: 75%;
}

.skeleton-line.medium {
  height: 12px;
  width: 90%;
}

@keyframes pulse {
  0%, 100% {
    opacity: 0.45;
  }
  50% {
    opacity: 0.9;
  }
}

@media (max-width: 1280px) {
  .cards-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 768px) {
  .cards-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 520px) {
  .cards-grid {
    grid-template-columns: 1fr;
  }
}
</style>
