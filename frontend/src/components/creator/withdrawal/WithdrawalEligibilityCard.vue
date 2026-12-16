<script setup lang="ts">
import { computed } from 'vue'
import type { CreatorWithdrawalBalance } from '@/types/withdrawal'
import { formatCoin, formatVnd } from '@/utils/withdrawal'

const props = defineProps<{
  balance: CreatorWithdrawalBalance | null
  bankAccountsCount: number
  isLoading: boolean
  error: string | null
}>()

const emit = defineEmits<{
  (e: 'open-create'): void
  (e: 'open-add-bank'): void
  (e: 'retry'): void
}>()

const isEligible = computed(() => {
  if (!props.balance) return false
  return (
    props.balance.can_withdraw &&
    !props.balance.needs_withdrawal_reconciliation &&
    props.balance.debt_balance_coins <= 0 &&
    props.balance.eligible_vnd >= props.balance.min_withdrawal_vnd
  )
})

const canClickCreate = computed(() => isEligible.value && props.bankAccountsCount > 0 && !props.isLoading)

const statusNotice = computed(() => {
  if (!props.balance) return null
  if (props.balance.needs_withdrawal_reconciliation) {
    return {
      type: 'warning',
      message:
        props.balance.block_reason ||
        'Ví của bạn đang cần Quản trị viên đối soát thủ công trước khi tạo yêu cầu rút tiền.',
    }
  }
  if (props.balance.debt_balance_coins > 0) {
    return {
      type: 'danger',
      message:
        props.balance.block_reason ||
        `Bạn đang có ${formatCoin(props.balance.debt_balance_coins)} Coin công nợ chưa khấu trừ hết.`,
    }
  }
  if (!props.balance.can_withdraw) {
    return {
      type: 'warning',
      message:
        props.balance.block_reason ||
        `Số dư đủ điều kiện rút hiện tại (${formatVnd(props.balance.eligible_vnd)}) chưa đạt mức tối thiểu ${formatVnd(props.balance.min_withdrawal_vnd)}.`,
    }
  }
  if (props.bankAccountsCount === 0) {
    return {
      type: 'info',
      message: 'Bạn đủ điều kiện rút tiền. Hãy thêm ít nhất một tài khoản ngân hàng nhận tiền trước khi gửi yêu cầu.',
    }
  }
  return {
    type: 'success',
    message: `Bạn đủ điều kiện rút tối đa ${formatVnd(props.balance.eligible_vnd)} (${formatCoin(props.balance.eligible_coins)} Coin).`,
  }
})
</script>

<template>
  <section class="eligibility-card" aria-label="Điều kiện và hạn mức rút tiền">
    <div v-if="error" class="eligibility-banner banner-danger" role="alert">
      <div class="banner-text-group">
        <span class="banner-icon" aria-hidden="true"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <span>{{ error }}</span>
      </div>
      <button type="button" class="btn-retry-inline" :disabled="isLoading" @click="emit('retry')">
        {{ isLoading ? 'Đang thử lại...' : 'Thử lại' }}
      </button>
    </div>

    <div v-if="isLoading && !balance" class="eligibility-loading">
      Đang kiểm tra điều kiện rút tiền...
    </div>

    <div v-else-if="balance" class="eligibility-main">
      <div class="eligibility-info">
        <div class="eligibility-header">
          <h2 class="section-title">Điều kiện rút tiền</h2>
          <span
            class="eligibility-pill"
            :class="isEligible ? 'pill-ready' : 'pill-blocked'"
          >
            <template v-if="isEligible"><i class="fa-solid fa-check" aria-hidden="true"></i> Đủ điều kiện rút</template><template v-else><i class="fa-solid fa-xmark" aria-hidden="true"></i> Chưa thể rút</template>
          </span>
        </div>

        <div class="rules-grid">
          <div class="rule-item">
            <span class="rule-label">Mức rút tối thiểu</span>
            <strong class="rule-value">{{ formatVnd(balance.min_withdrawal_vnd) }}</strong>
          </div>
          <div class="rule-item">
            <span class="rule-label">Tỷ lệ quy đổi</span>
            <strong class="rule-value coin-rate">
              1 Coin = {{ formatVnd(balance.exchange_rate) }}
            </strong>
          </div>
          <div class="rule-item">
            <span class="rule-label">Phí rút tiền</span>
            <strong class="rule-value">{{ formatVnd(balance.fee_vnd) }}</strong>
          </div>
          <div class="rule-item">
            <span class="rule-label">Tối đa hiện tại</span>
            <strong class="rule-value text-primary">{{ formatVnd(balance.eligible_vnd) }}</strong>
          </div>
          <div class="rule-item">
            <span class="rule-label">Yêu cầu đang mở</span>
            <strong class="rule-value">
              {{ balance.active_requests_count }} / {{ balance.max_active_requests }}
            </strong>
          </div>
        </div>
      </div>

      <div class="eligibility-actions">
        <button
          type="button"
          class="btn-primary-cta"
          :disabled="!canClickCreate"
          @click="emit('open-create')"
        >
          <span><i class="fa-solid fa-money-bill-transfer" aria-hidden="true"></i></span>
          <span>Tạo yêu cầu rút tiền</span>
        </button>

        <button
          v-if="isEligible && bankAccountsCount === 0"
          type="button"
          class="btn-secondary-cta"
          @click="emit('open-add-bank')"
        >
          <span><i class="fa-solid fa-building-columns" aria-hidden="true"></i></span>
          <span>Thêm tài khoản ngân hàng</span>
        </button>
      </div>
    </div>

    <div
      v-if="balance && statusNotice"
      class="eligibility-banner"
      :class="`banner-${statusNotice.type}`"
      role="status"
    >
      <span class="banner-icon" aria-hidden="true">
        <i class="fa-solid" :class="statusNotice.type === 'success' ? 'fa-check' : statusNotice.type === 'danger' ? 'fa-triangle-exclamation' : 'fa-circle-info'" aria-hidden="true"></i>
      </span>
      <span>{{ statusNotice.message }}</span>
    </div>
  </section>
</template>

<style scoped>
.eligibility-card {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  padding: var(--spacing-lg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.eligibility-main {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-lg);
  flex-wrap: wrap;
}

.eligibility-info {
  flex: 1;
  min-width: 260px;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.eligibility-header {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  flex-wrap: wrap;
}

.section-title {
  margin: 0;
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-primary);
}

.eligibility-pill {
  padding: 3px 10px;
  border-radius: var(--radius-full);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
}

.pill-ready {
  background-color: var(--color-success-soft);
  color: var(--color-success);
}

.pill-blocked {
  background-color: var(--color-warning-soft);
  color: var(--color-warning);
}

.rules-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: var(--spacing-sm);
}

.rule-item {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.rule-label {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.rule-value {
  font-size: var(--font-size-sm);
  color: var(--color-text-primary);
}

.coin-rate {
  color: var(--color-warning);
}

.text-primary {
  color: var(--color-primary);
}

.eligibility-actions {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  min-width: 210px;
}

.btn-primary-cta {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 12px 20px;
  border-radius: var(--radius-md);
  border: none;
  background-color: var(--color-primary);
  color: var(--color-text-inverse);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
  transition: background-color var(--transition-fast), opacity var(--transition-fast);
}

.btn-primary-cta:hover:not(:disabled) {
  background-color: var(--color-primary-hover);
}

.btn-primary-cta:active:not(:disabled) {
  background-color: var(--color-primary-active);
}

.btn-primary-cta:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.btn-secondary-cta {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 10px 16px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-accent);
  background-color: var(--color-primary-soft);
  color: var(--color-primary);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.eligibility-loading {
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
}

.eligibility-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 14px;
  border-radius: var(--radius-md);
  font-size: var(--font-size-sm);
  line-height: 1.5;
  border: 1px solid transparent;
  flex-wrap: wrap;
}

.banner-text-group {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn-retry-inline {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid currentColor;
  background: transparent;
  color: inherit;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.btn-retry-inline:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.banner-success {
  background-color: var(--color-success-soft);
  border-color: rgba(16, 185, 129, 0.3);
  color: var(--color-success);
}

.banner-warning {
  background-color: var(--color-warning-soft);
  border-color: rgba(245, 158, 11, 0.35);
  color: var(--color-warning);
}

.banner-danger {
  background-color: var(--color-danger-soft);
  border-color: rgba(239, 68, 68, 0.35);
  color: var(--color-danger);
}

.banner-info {
  background-color: var(--color-primary-soft);
  border-color: rgba(56, 189, 248, 0.35);
  color: var(--color-primary);
}

@media (max-width: 1080px) {
  .rules-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .rules-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .eligibility-actions {
    width: 100%;
  }
}
</style>
