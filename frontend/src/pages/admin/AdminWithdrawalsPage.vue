<script setup lang="ts">
import { onMounted, onUnmounted, ref, toRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AdminLayout from '@/layouts/AdminLayout.vue'
import AdminWithdrawalStatsCards from '@/components/admin/withdrawal/AdminWithdrawalStatsCards.vue'
import AdminWithdrawalTable from '@/components/admin/withdrawal/AdminWithdrawalTable.vue'
import AdminWithdrawalDetailModal from '@/components/admin/withdrawal/AdminWithdrawalDetailModal.vue'
import AdminWithdrawalActionModal from '@/components/admin/withdrawal/AdminWithdrawalActionModal.vue'
import {
  AdminWithdrawalService,
  type AdminWithdrawalTransitionAction,
} from '@/services/adminWithdrawalService'
import { useAuthStore } from '@/stores/auth'
import { useWithdrawalRealtime } from '@/composables/useWithdrawalRealtime'
import { mapWithdrawalApiError } from '@/utils/withdrawal'
import type {
  AdminWithdrawalDetail,
  AdminWithdrawalStats,
  AdminWithdrawalSummary,
} from '@/types/adminWithdrawal'
import type {
  WithdrawalPaginationMeta,
  WithdrawalStatus,
} from '@/types/withdrawal'
import type { WithdrawalEventName, WithdrawalRealtimePayload } from '@/types/notification'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

// Dashboard & List State (strictly sourced from real API)
const stats = ref<AdminWithdrawalStats | null>(null)
const withdrawals = ref<AdminWithdrawalSummary[]>([])
const meta = ref<WithdrawalPaginationMeta | null>(null)
const isLoading = ref(false)
const loadError = ref<string | null>(null)

// Filters & Pagination
const searchQuery = ref('')
const statusFilter = ref<WithdrawalStatus | 'all'>('all')
const startDate = ref('')
const endDate = ref('')
const currentPage = ref(1)
const perPage = ref(20)

// Feedback Banner
const feedbackMessage = ref<string | null>(null)
const feedbackType = ref<'success' | 'error'>('success')
let feedbackTimer: ReturnType<typeof setTimeout> | null = null

// Detail & FSM Action Modal State
const selectedWithdrawalId = ref<number | null>(null)
const isDetailModalOpen = ref(false)
const detailRefreshKey = ref(0)

const activeAction = ref<AdminWithdrawalTransitionAction | null>(null)
const activeActionTarget = ref<AdminWithdrawalDetail | null>(null)
const isActionModalOpen = ref(false)

let fetchSequence = 0

function showFeedback(message: string, type: 'success' | 'error' = 'success') {
  feedbackMessage.value = message
  feedbackType.value = type
  if (feedbackTimer) clearTimeout(feedbackTimer)
  feedbackTimer = setTimeout(() => {
    feedbackMessage.value = null
  }, 5500)
}

async function loadWithdrawals(page = currentPage.value) {
  const seq = ++fetchSequence
  isLoading.value = true
  loadError.value = null
  currentPage.value = page

  try {
    const res = await AdminWithdrawalService.listWithdrawals({
      status: statusFilter.value,
      q: searchQuery.value,
      start_date: startDate.value || undefined,
      end_date: endDate.value || undefined,
      page,
      per_page: perPage.value,
    })

    if (seq !== fetchSequence) return
    withdrawals.value = res.data
    stats.value = res.stats
    meta.value = res.meta
  } catch (err: unknown) {
    if (seq !== fetchSequence) return
    loadError.value = mapWithdrawalApiError(
      err,
      'Không thể tải dữ liệu yêu cầu rút tiền từ máy chủ.'
    )
  } finally {
    if (seq === fetchSequence) {
      isLoading.value = false
    }
  }
}

function handleApplyFilters() {
  if (startDate.value && endDate.value && startDate.value > endDate.value) {
    showFeedback('Ngày bắt đầu không được lớn hơn ngày kết thúc.', 'error')
    return
  }
  loadWithdrawals(1)
}

function handleResetFilters() {
  searchQuery.value = ''
  statusFilter.value = 'all'
  startDate.value = ''
  endDate.value = ''
  loadWithdrawals(1)
}

function handlePageChange(page: number) {
  if (meta.value && (page < 1 || page > meta.value.last_page)) return
  loadWithdrawals(page)
}

function openDetailModal(id: number) {
  selectedWithdrawalId.value = id
  isDetailModalOpen.value = true
}

function closeDetailModal() {
  isDetailModalOpen.value = false
  selectedWithdrawalId.value = null
  if (route.params.id) {
    router.replace({ path: '/admin/withdrawals' }).catch(() => {})
  }
}

function handleRequestAction(payload: {
  action: AdminWithdrawalTransitionAction
  detail: AdminWithdrawalDetail
}) {
  activeAction.value = payload.action
  activeActionTarget.value = payload.detail
  isActionModalOpen.value = true
}

function closeActionModal() {
  isActionModalOpen.value = false
  activeAction.value = null
  activeActionTarget.value = null
}

async function handleActionCompleted(result: { message: string; data: AdminWithdrawalDetail }) {
  closeActionModal()
  showFeedback(result.message, 'success')
  detailRefreshKey.value++
  await loadWithdrawals(currentPage.value)
}

async function handleWalletReconciled(message: string) {
  showFeedback(message, 'success')
  await loadWithdrawals(currentPage.value)
}

// Deep-link synchronization (/admin/withdrawals/:id)
function syncDeepLinkRoute() {
  const rawId = route.params.id
  if (rawId) {
    const parsed = Number(rawId)
    if (Number.isInteger(parsed) && parsed > 0) {
      openDetailModal(parsed)
    }
  }
}

watch(
  () => route.params.id,
  () => {
    syncDeepLinkRoute()
  }
)

// Realtime Integration (Echo/Reverb via useWithdrawalRealtime)
// Strictly re-fetches authoritative stats & list from Backend API rather than mutating numbers from payload
function handleAdminRealtimeEvent(
  _eventName: WithdrawalEventName,
  payload: WithdrawalRealtimePayload
) {
  loadWithdrawals(currentPage.value)
  if (
    isDetailModalOpen.value &&
    selectedWithdrawalId.value &&
    Number(payload?.withdrawal_id) === selectedWithdrawalId.value
  ) {
    detailRefreshKey.value++
  }
}

function handleRealtimeReconnect() {
  loadWithdrawals(currentPage.value)
  if (isDetailModalOpen.value && selectedWithdrawalId.value) {
    detailRefreshKey.value++
  }
}

useWithdrawalRealtime(toRef(authStore, 'user'), {
  onAdminEvent: handleAdminRealtimeEvent,
  onReconnect: handleRealtimeReconnect,
})

// Window notification fallback
function handleWindowNotification(event: Event) {
  const customEv = event as CustomEvent
  const notifType = String(customEv.detail?.notification?.type ?? '')
  if (notifType.startsWith('withdrawal_')) {
    loadWithdrawals(currentPage.value)
    if (isDetailModalOpen.value && selectedWithdrawalId.value) {
      detailRefreshKey.value++
    }
  }
}

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('app:notification-received', handleWindowNotification)
  }
  syncDeepLinkRoute()
  loadWithdrawals(1)
})

onUnmounted(() => {
  fetchSequence++
  if (feedbackTimer) clearTimeout(feedbackTimer)
  if (typeof window !== 'undefined') {
    window.removeEventListener('app:notification-received', handleWindowNotification)
  }
})
</script>

<template>
  <AdminLayout>
    <div class="admin-withdrawals-page">
      <!-- Page Header -->
      <header class="page-header">
        <div class="header-titles">
          <h1 class="page-title">Quản lý Rút tiền người sáng tác</h1>
          <p class="page-subtitle">
            Tiếp nhận, kiểm tra snapshot ngân hàng & QR bảo mật, xác nhận tất toán hoặc hoàn trả
            Coin giữ chỗ cho tác giả.
          </p>
        </div>

        <div class="header-actions">
          <button
            type="button"
            class="btn-refresh"
            :disabled="isLoading"
            @click="loadWithdrawals(currentPage)"
          >
            <span class="refresh-icon" :class="{ spinning: isLoading }" aria-hidden="true"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i></span>
            <span>{{ isLoading ? 'Đang tải...' : 'Làm mới' }}</span>
          </button>
        </div>
      </header>

      <!-- Feedback Banner -->
      <div
        v-if="feedbackMessage"
        class="feedback-banner"
        :class="`is-${feedbackType}`"
        role="status"
      >
        <span><i :class="feedbackType === 'success' ? 'fa-solid fa-check' : 'fa-solid fa-triangle-exclamation'" aria-hidden="true"></i> {{ feedbackMessage }}</span>
        <button type="button" class="dismiss-btn" @click="feedbackMessage = null"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
      </div>

      <!-- Area A: Dashboard Statistics -->
      <AdminWithdrawalStatsCards
        :stats="stats"
        :is-loading="isLoading"
        :error="!stats ? loadError : null"
        @retry="loadWithdrawals(currentPage)"
      />

      <!-- Area B: Search, Filters & Paginated Request List -->
      <AdminWithdrawalTable
        v-model:search-query="searchQuery"
        v-model:status-filter="statusFilter"
        v-model:start-date="startDate"
        v-model:end-date="endDate"
        :items="withdrawals"
        :meta="meta"
        :is-loading="isLoading"
        :error="loadError"
        @apply-filters="handleApplyFilters"
        @reset-filters="handleResetFilters"
        @change-page="handlePageChange"
        @select-detail="openDetailModal"
        @retry="loadWithdrawals(currentPage)"
      />

      <!-- Area C: Request Detail, Masked/Revealed Bank, QR, Timeline & Reconciliation -->
      <AdminWithdrawalDetailModal
        :is-open="isDetailModalOpen"
        :withdrawal-id="selectedWithdrawalId"
        :refresh-key="detailRefreshKey"
        @close="closeDetailModal"
        @request-action="handleRequestAction"
        @reconciled="handleWalletReconciled"
      />

      <!-- Area D: State Machine Transition Modal -->
      <AdminWithdrawalActionModal
        :is-open="isActionModalOpen"
        :action="activeAction"
        :withdrawal="activeActionTarget"
        :can-manage="activeActionTarget?.permissions?.can_manage"
        @close="closeActionModal"
        @completed="handleActionCompleted"
      />
    </div>
  </AdminLayout>
</template>

<style scoped>
.admin-withdrawals-page {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-lg);
  max-width: 1440px;
  margin: 0 auto;
  width: 100%;
}

.page-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--spacing-md);
}

.header-titles {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.page-title {
  margin: 0;
  font-size: var(--font-size-2xl);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
}

.page-subtitle {
  margin: 0;
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
}

.btn-refresh {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 16px;
  border-radius: var(--radius-md);
  border: 1px solid rgba(245, 158, 11, 0.4);
  background-color: rgba(245, 158, 11, 0.12);
  color: #fbbf24;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.btn-refresh:hover:not(:disabled) {
  background-color: rgba(245, 158, 11, 0.22);
  color: #ffffff;
}

.btn-refresh:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.refresh-icon.spinning {
  display: inline-block;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

.feedback-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-md);
  padding: 12px 16px;
  border-radius: var(--radius-md);
  font-size: var(--font-size-sm);
}

.feedback-banner.is-success {
  background-color: var(--color-success-soft);
  border: 1px solid rgba(16, 185, 129, 0.35);
  color: #6ee7b7;
}

.feedback-banner.is-error {
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: #fca5a5;
}

.dismiss-btn {
  background: transparent;
  border: none;
  color: inherit;
  cursor: pointer;
  font-size: 14px;
}

@media (max-width: 640px) {
  .page-header {
    flex-direction: column;
    align-items: stretch;
  }

  .btn-refresh {
    justify-content: center;
  }
}
</style>
