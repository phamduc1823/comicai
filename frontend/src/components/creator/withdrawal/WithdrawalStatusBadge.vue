<script setup lang="ts">
import { computed } from 'vue'
import type { WithdrawalStatus } from '@/types/withdrawal'
import { getWithdrawalStatusMeta } from '@/utils/withdrawal'

const props = defineProps<{
  status: WithdrawalStatus | string
}>()

const meta = computed(() => getWithdrawalStatusMeta(props.status))
</script>

<template>
  <span
    class="withdrawal-status-badge"
    :class="`variant-${meta.variant}`"
    :aria-label="`Trạng thái: ${meta.label}`"
  >
    <span class="status-icon" aria-hidden="true"><i :class="meta.icon" aria-hidden="true"></i></span>
    <span class="status-label">{{ meta.label }}</span>
  </span>
</template>

<style scoped>
.withdrawal-status-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: var(--radius-full);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  line-height: 1.2;
  white-space: nowrap;
  border: 1px solid transparent;
}

.status-icon {
  font-size: 11px;
  line-height: 1;
}

.variant-warning {
  background-color: var(--color-warning-soft);
  color: var(--color-warning);
  border-color: rgba(245, 158, 11, 0.35);
}

.variant-primary {
  background-color: var(--color-primary-soft);
  color: var(--color-primary);
  border-color: rgba(56, 189, 248, 0.35);
}

.variant-success {
  background-color: var(--color-success-soft);
  color: var(--color-success);
  border-color: rgba(16, 185, 129, 0.35);
}

.variant-danger {
  background-color: var(--color-danger-soft);
  color: var(--color-danger);
  border-color: rgba(239, 68, 68, 0.35);
}

.variant-neutral {
  background-color: var(--color-bg-elevated);
  color: var(--color-text-secondary);
  border-color: var(--color-border-subtle);
}
</style>
