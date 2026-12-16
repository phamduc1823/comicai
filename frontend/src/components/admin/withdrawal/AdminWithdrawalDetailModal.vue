<script setup lang="ts">
import { withdrawableLedgerLabel, auditActionLabel } from '@/utils/labels'
import { computed, onUnmounted, ref, watch } from 'vue'
import PrivateQrPreview from '@/components/creator/withdrawal/PrivateQrPreview.vue'
import WithdrawalStatusBadge from '@/components/creator/withdrawal/WithdrawalStatusBadge.vue'
import AdminRevealBankModal from '@/components/admin/withdrawal/AdminRevealBankModal.vue'
import {
  AdminWithdrawalService,
  getAllowedAdminTransitions,
  type AdminWithdrawalTransitionAction,
} from '@/services/adminWithdrawalService'
import type {
  AdminRevealedBankAccount,
  AdminWalletReconciliationDetail,
  AdminWithdrawalDetail,
} from '@/types/adminWithdrawal'
import {
  formatCoin,
  formatDateTime,
  formatVnd,
  generateIdempotencyKey,
   getWithdrawalStatusMeta,
  mapWithdrawalApiError,
} from '@/utils/withdrawal'

const props = defineProps<{
  isOpen: boolean
  withdrawalId: number | null
  refreshKey?: number
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'requestAction', payload: { action: AdminWithdrawalTransitionAction; detail: AdminWithdrawalDetail }): void
  (e: 'reconciled', message: string): void
}>()

const detail = ref<AdminWithdrawalDetail | null>(null)
const isLoading = ref(false)
const errorMessage = ref<string | null>(null)
const activeTab = ref<'overview' | 'audit' | 'reconciliation'>('overview')

// Ephemeral in-memory revealed account number ONLY (NEVER stored in Web Storage or logs)
const revealedAccountNumber = ref<string | null>(null)
const isRevealModalOpen = ref(false)
let revealAutoHideTimer: ReturnType<typeof setTimeout> | null = null

// Copy feedback
const copiedField = ref<string | null>(null)
let copyTimer: ReturnType<typeof setTimeout> | null = null

// Wallet Reconciliation inspection & manual form state
const reconciliation = ref<AdminWalletReconciliationDetail | null>(null)
const isReconLoading = ref(false)
const reconError = ref<string | null>(null)
const reconTargetCoins = ref<number>(0)
const reconReason = ref('')
const reconEvidence = ref('')
const isReconSubmitting = ref(false)
const reconSubmitError = ref<string | null>(null)
const lastReconSignature = ref<string | null>(null)
const reconIdempotencyKey = ref<string | null>(null)

let detailFetchToken = 0

function clearRevealedBankAccount() {
  revealedAccountNumber.value = null
  if (revealAutoHideTimer) {
    clearTimeout(revealAutoHideTimer)
    revealAutoHideTimer = null
  }
}

function resetReconciliationState() {
  reconciliation.value = null
  isReconLoading.value = false
  reconError.value = null
  reconTargetCoins.value = 0
  reconReason.value = ''
  reconEvidence.value = ''
  isReconSubmitting.value = false
  reconSubmitError.value = null
  lastReconSignature.value = null
  reconIdempotencyKey.value = null
}

async function fetchDetail() {
  if (!props.isOpen || !props.withdrawalId) return
  const token = ++detailFetchToken
  isLoading.value = true
  errorMessage.value = null

  try {
    const res = await AdminWithdrawalService.getWithdrawalDetail(props.withdrawalId)
    if (token !== detailFetchToken) return
    detail.value = res
    if (res.creator_wallet) {
      reconTargetCoins.value = res.creator_wallet.withdrawable_balance
    }
  } catch (err: unknown) {
    if (token !== detailFetchToken) return
    errorMessage.value = mapWithdrawalApiError(
      err,
      'Không thể tải chi tiết yêu cầu rút tiền.'
    )
  } finally {
    if (token === detailFetchToken) {
      isLoading.value = false
    }
  }
}

watch(
  () => [props.isOpen, props.withdrawalId] as const,
  ([open, id], prev) => {
    const prevOpen = prev?.[0]
    const prevId = prev?.[1]
    if (!open || id !== prevId) {
      clearRevealedBankAccount()
      isRevealModalOpen.value = false
    }
    if (open && id) {
      if (!prevOpen || id !== prevId) {
        detail.value = null
        activeTab.value = 'overview'
        resetReconciliationState()
      }
      fetchDetail()
    } else if (!open) {
      detailFetchToken++
      detail.value = null
      resetReconciliationState()
    }
  },
  { immediate: true }
)

watch(
  () => props.refreshKey,
  () => {
    if (props.isOpen && props.withdrawalId) {
      fetchDetail()
      if (activeTab.value === 'reconciliation' && detail.value?.creator_wallet?.id) {
        loadReconciliationDetails(detail.value.creator_wallet.id)
      }
    }
  }
)

onUnmounted(() => {
  detailFetchToken++
  clearRevealedBankAccount()
  if (copyTimer) clearTimeout(copyTimer)
})

const allowedActions = computed<AdminWithdrawalTransitionAction[]>(() => {
  if (!detail.value) return []
  return getAllowedAdminTransitions(detail.value.status, detail.value.permissions.can_manage)
})

const canRevealBank = computed(() => {
  return Boolean(detail.value?.permissions?.can_reveal_bank_account)
})

const canViewQr = computed(() => {
  return Boolean(detail.value?.permissions?.can_view_qr)
})

function openRevealPrompt() {
  if (!detail.value || !canRevealBank.value) return
  isRevealModalOpen.value = true
}

function handleRevealed(result: AdminRevealedBankAccount) {
  isRevealModalOpen.value = false
  clearRevealedBankAccount()
  revealedAccountNumber.value = result.account_number

  // Auto-clear ephemeral plaintext after 60 seconds
  revealAutoHideTimer = setTimeout(() => {
    revealedAccountNumber.value = null
    revealAutoHideTimer = null
  }, 60_000)

  // Refresh detail so sensitive_access_logs updates immediately
  fetchDetail()
}

async function copyValue(value: string, key: string) {
  try {
    await navigator.clipboard.writeText(value)
    copiedField.value = key
    if (copyTimer) clearTimeout(copyTimer)
    copyTimer = setTimeout(() => {
      copiedField.value = null
    }, 2000)
  } catch {
    // Ignore clipboard failure without logging sensitive value
  }
}

function handleClose() {
  clearRevealedBankAccount()
  emit('close')
}

async function loadReconciliationDetails(walletId?: number) {
  const targetWalletId = walletId ?? detail.value?.creator_wallet?.id
  if (!targetWalletId || isReconLoading.value) return

  isReconLoading.value = true
  reconError.value = null
  try {
    const res = await AdminWithdrawalService.getWalletReconciliation(targetWalletId)
    reconciliation.value = res
    reconTargetCoins.value = res.wallet.withdrawable_balance
  } catch (err: unknown) {
    reconError.value = mapWithdrawalApiError(
      err,
      'Không thể tải chi tiết đối soát ví người sáng tác.'
    )
  } finally {
    isReconLoading.value = false
  }
}

function switchTab(tab: 'overview' | 'audit' | 'reconciliation') {
  activeTab.value = tab
  if (tab === 'reconciliation' && !reconciliation.value && detail.value?.creator_wallet?.id) {
    loadReconciliationDetails(detail.value.creator_wallet.id)
  }
}

async function submitManualReconciliation() {
  const walletId = reconciliation.value?.wallet.id ?? detail.value?.creator_wallet?.id
  if (!walletId || isReconSubmitting.value) return

  reconSubmitError.value = null
  const cleanReason = reconReason.value.trim()
  const cleanEvidence = reconEvidence.value.trim()
  const target = Math.trunc(Number(reconTargetCoins.value))

  if (!Number.isFinite(target) || target < 0) {
    reconSubmitError.value = 'Số dư withdrawable mục tiêu phải là số nguyên không âm.'
    return
  }
  if (cleanReason.length < 10) {
    reconSubmitError.value = 'Lý do đối soát phải có ít nhất 10 ký tự.'
    return
  }
  if (cleanEvidence.length < 3) {
    reconSubmitError.value = 'Mã/căn cứ đối soát phải có ít nhất 3 ký tự.'
    return
  }

  const sig = JSON.stringify({ walletId, target, cleanReason, cleanEvidence })
  if (lastReconSignature.value !== sig || !reconIdempotencyKey.value) {
    lastReconSignature.value = sig
    reconIdempotencyKey.value = generateIdempotencyKey('recon')
  }

  isReconSubmitting.value = true
  try {
    const res = await AdminWithdrawalService.reconcileWallet(
      walletId,
      {
        target_withdrawable_balance: target,
        reason: cleanReason,
        evidence_reference: cleanEvidence,
      },
      reconIdempotencyKey.value
    )
    reconReason.value = ''
    reconEvidence.value = ''
    await Promise.all([fetchDetail(), loadReconciliationDetails(walletId)])
    emit('reconciled', res.message)
  } catch (err: unknown) {
    reconSubmitError.value = mapWithdrawalApiError(
      err,
      'Không thể thực hiện đối soát ví thủ công.'
    )
  } finally {
    isReconSubmitting.value = false
  }
}

function formatStatusLabel(status: string | null): string {
  if (!status) return 'Khởi tạo'
  return getWithdrawalStatusMeta(status).label
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="detail-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="admin-withdrawal-detail-title"
      @click.self="handleClose"
    >
      <div class="detail-modal-card">
        <!-- Header -->
        <header class="detail-header">
          <div class="header-left">
            <h2 id="admin-withdrawal-detail-title" class="detail-title">
              Chi tiết Yêu cầu Rút tiền
              <span v-if="detail" class="code-pill">#{{ detail.withdrawal_code }}</span>
            </h2>
            <div v-if="detail" class="header-meta">
              <WithdrawalStatusBadge :status="detail.status" />
              <span class="meta-dot">·</span>
              <span>Gửi lúc {{ formatDateTime(detail.created_at) }}</span>
            </div>
          </div>

          <button
            type="button"
            class="close-btn"
            aria-label="Đóng chi tiết yêu cầu rút tiền"
            @click="handleClose"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </header>

        <!-- Navigation Tabs -->
        <div v-if="detail" class="detail-tabs" role="tablist">
          <button
            type="button"
            role="tab"
            :aria-selected="activeTab === 'overview'"
            class="tab-btn"
            :class="{ active: activeTab === 'overview' }"
            @click="switchTab('overview')"
          >
            <i class="fa-solid fa-building-columns" aria-hidden="true"></i> Thông tin & Ngân hàng
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="activeTab === 'audit'"
            class="tab-btn"
            :class="{ active: activeTab === 'audit' }"
            @click="switchTab('audit')"
          >
            <i class="fa-solid fa-file-contract" aria-hidden="true"></i> Lịch sử xử lý & Kiểm toán ({{ detail.status_histories.length }})
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="activeTab === 'reconciliation'"
            class="tab-btn"
            :class="{ active: activeTab === 'reconciliation' }"
            @click="switchTab('reconciliation')"
          >
            <i class="fa-solid fa-scale-balanced" aria-hidden="true"></i> Đối soát ví người sáng tác
            <span
              v-if="detail.creator_wallet?.needs_withdrawal_reconciliation"
              class="flag-dot"
              title="Ví đang cần đối soát thủ công"
            >
              !
            </span>
          </button>
        </div>

        <!-- Body -->
        <div class="detail-body">
          <div v-if="isLoading && !detail" class="state-box" aria-busy="true">
            <span class="spinner" aria-hidden="true"></span>
            <span>Đang tải chi tiết yêu cầu rút tiền...</span>
          </div>

          <div v-else-if="errorMessage && !detail" class="state-box error" role="alert">
            <span><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ errorMessage }}</span>
            <button type="button" class="btn-retry" @click="fetchDetail">Thử lại</button>
          </div>

          <template v-else-if="detail">
            <div v-if="errorMessage" class="inline-error" role="alert">
              <span><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ errorMessage }}</span>
              <button type="button" class="btn-retry" @click="fetchDetail">Thử lại</button>
            </div>

            <!-- TAB 1: OVERVIEW & BANK SNAPSHOT -->
            <div v-if="activeTab === 'overview'" class="tab-panel">
              <div class="info-columns">
                <!-- Creator & Amount Card -->
                <section class="panel-card">
                  <h3 class="card-heading">Thông tin người sáng tác & Giá trị rút</h3>
                  <dl class="kv-list">
                    <div class="kv-row">
                      <dt>Người sáng tác:</dt>
                      <dd>
                        <strong>{{ detail.creator?.name || `Người sáng tác #${detail.creator_id}` }}</strong>
                        <span v-if="detail.creator?.email" class="sub-line">
                          {{ detail.creator.email }} (ID #{{ detail.creator_id }})
                        </span>
                      </dd>
                    </div>
                    <div class="kv-row">
                      <dt>Mã yêu cầu:</dt>
                      <dd class="mono-row">
                        <span class="mono-amber">#{{ detail.withdrawal_code }}</span>
                        <button
                          type="button"
                          class="btn-copy-xs"
                          @click="copyValue(detail.withdrawal_code, 'code')"
                        >
                          {{ copiedField === 'code' ? 'Đã chép' : 'Sao chép' }}
                        </button>
                      </dd>
                    </div>
                    <div class="kv-row">
                      <dt>Số tiền yêu cầu:</dt>
                      <dd><strong class="vnd-highlight">{{ formatVnd(detail.amount_vnd) }}</strong></dd>
                    </div>
                    <div class="kv-row">
                      <dt>Phí xử lý:</dt>
                      <dd>{{ formatVnd(detail.fee_vnd) }}</dd>
                    </div>
                    <div class="kv-row">
                      <dt>Thực nhận chuyển khoản:</dt>
                      <dd><strong class="text-success">{{ formatVnd(detail.net_amount_vnd) }}</strong></dd>
                    </div>
                    <div class="kv-row">
                      <dt>Số Coin giữ chỗ:</dt>
                      <dd>
                        <strong class="text-gold"><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ formatCoin(detail.amount_coin) }} Coin</strong>
                        <span class="sub-line">Tỷ giá: 1 Coin = {{ formatVnd(detail.exchange_rate) }}</span>
                      </dd>
                    </div>
                    <div v-if="detail.bank_transaction_reference" class="kv-row">
                      <dt>Mã tham chiếu NH:</dt>
                      <dd class="mono-row">
                        <span class="mono">{{ detail.bank_transaction_reference }}</span>
                        <button
                          type="button"
                          class="btn-copy-xs"
                          @click="copyValue(detail.bank_transaction_reference!, 'bank_ref')"
                        >
                          {{ copiedField === 'bank_ref' ? 'Đã chép' : 'Sao chép' }}
                        </button>
                      </dd>
                    </div>
                    <div v-if="detail.bank_error_code" class="kv-row">
                      <dt>Mã lỗi ngân hàng:</dt>
                      <dd><span class="mono text-danger">{{ detail.bank_error_code }}</span></dd>
                    </div>
                    <div v-if="detail.reason" class="kv-row">
                      <dt>Ghi chú / Lý do:</dt>
                      <dd class="reason-text">{{ detail.reason }}</dd>
                    </div>
                  </dl>
                </section>

                <!-- Immutable Bank Snapshot & Private QR -->
                <section class="panel-card">
                  <h3 class="card-heading">Thông tin ngân hàng nhận tiền</h3>
                  <p class="snapshot-hint">
                    Thông tin dưới đây được chụp bất biến tại thời điểm người sáng tác gửi yêu cầu.
                  </p>

                  <dl class="kv-list">
                    <div class="kv-row">
                      <dt>Ngân hàng:</dt>
                      <dd>
                        <strong>{{ detail.bank_name }}</strong>
                        <span v-if="detail.bank_code" class="sub-inline">({{ detail.bank_code }})</span>
                      </dd>
                    </div>
                    <div class="kv-row">
                      <dt>Chủ tài khoản:</dt>
                      <dd>
                        <strong>{{ detail.account_holder_name }}</strong>
                      </dd>
                    </div>
                    <div v-if="detail.branch" class="kv-row">
                      <dt>Chi nhánh:</dt>
                      <dd>{{ detail.branch }}</dd>
                    </div>
                    <div class="kv-row">
                      <dt>Số tài khoản:</dt>
                      <dd class="account-reveal-cell">
                        <template v-if="revealedAccountNumber">
                          <div class="revealed-box">
                            <strong class="mono revealed-number">{{ revealedAccountNumber }}</strong>
                            <div class="revealed-actions">
                              <button
                                type="button"
                                class="btn-copy-xs"
                                @click="copyValue(revealedAccountNumber, 'stk')"
                              >
                                <template v-if="copiedField === 'stk'"><i class="fa-solid fa-check" aria-hidden="true"></i> Đã sao chép</template><template v-else><i class="fa-solid fa-clipboard" aria-hidden="true"></i> Sao chép STK</template>
                              </button>
                              <button
                                type="button"
                                class="btn-hide-xs"
                                @click="clearRevealedBankAccount"
                              >
                                <i class="fa-solid fa-eye-slash" aria-hidden="true"></i> Ẩn ngay
                              </button>
                            </div>
                          </div>
                        </template>
                        <template v-else>
                          <div class="masked-box">
                            <span class="mono masked-number">{{ detail.account_number_masked }}</span>
                            <button
                              v-if="canRevealBank"
                              type="button"
                              class="btn-reveal"
                              @click="openRevealPrompt"
                            >
                              <i class="fa-solid fa-eye" aria-hidden="true"></i> Hiện số tài khoản đầy đủ
                            </button>
                            <span v-else class="policy-denied-note">
                              <i class="fa-solid fa-lock" aria-hidden="true"></i> Tài khoản quản trị viên hiện tại không có quyền giải mã STK
                            </span>
                          </div>
                        </template>
                      </dd>
                    </div>
                  </dl>

                  <!-- Private QR Snapshot -->
                  <div class="qr-section">
                    <span class="qr-label">Ảnh QR nhận tiền đính kèm:</span>
                    <PrivateQrPreview
                      v-if="detail.has_qr_image && canViewQr"
                      :qr-url="detail.qr_image_url"
                      :alt="`QR chuyển khoản #${detail.withdrawal_code}`"
                    />
                    <div v-else-if="detail.has_qr_image && !canViewQr" class="qr-unavailable">
                      <i class="fa-solid fa-lock" aria-hidden="true"></i> Bạn không có quyền xem ảnh QR bảo mật của yêu cầu này.
                    </div>
                    <div v-else class="qr-unavailable">
                      người sáng tác không đính kèm ảnh QR cho yêu cầu này.
                    </div>
                  </div>
                </section>
              </div>
            </div>

            <!-- TAB 2: STATUS TIMELINE & SENSITIVE ACCESS LOGS -->
            <div v-else-if="activeTab === 'audit'" class="tab-panel">
              <section class="panel-card">
                <h3 class="card-heading">Lịch sử chuyển trạng thái</h3>
                <div v-if="detail.status_histories.length === 0" class="muted-empty">
                  Chưa có bản ghi lịch sử trạng thái.
                </div>
                <ol v-else class="timeline-list">
                  <li v-for="h in detail.status_histories" :key="h.id" class="timeline-item">
                    <div class="timeline-dot"></div>
                    <div class="timeline-content">
                      <div class="timeline-top">
                        <span class="transition-text">
                          <strong>{{ formatStatusLabel(h.old_status) }}</strong>
                          <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                          <strong class="text-amber">{{ formatStatusLabel(h.new_status) }}</strong>
                        </span>
                        <span class="timeline-time">{{ formatDateTime(h.created_at) }}</span>
                      </div>
                      <div class="timeline-actor">
                        Thực hiện bởi:
                        <strong>{{ h.actor_name || `${h.actor_role} #${h.actor_id ?? '—'}` }}</strong>
                        ({{ h.actor_role }})
                      </div>
                      <p v-if="h.reason" class="timeline-reason">{{ h.reason }}</p>
                    </div>
                  </li>
                </ol>
              </section>

              <section class="panel-card">
                <h3 class="card-heading">
                  Nhật ký giải mã thông tin nhạy cảm ({{ detail.sensitive_access_logs.length }})
                </h3>
                <div v-if="detail.sensitive_access_logs.length === 0" class="muted-empty">
                  Chưa có thao tác giải mã số tài khoản nào trên yêu cầu này.
                </div>
                <div v-else class="audit-table-wrap">
                  <table class="mini-table">
                    <thead>
                      <tr>
                        <th>Thời gian</th>
                        <th>Quản trị viên thực hiện</th>
                        <th>Hành động</th>
                        <th>Lý do kiểm toán</th>
                        <th>IP</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="log in detail.sensitive_access_logs" :key="log.id">
                        <td>{{ formatDateTime(log.created_at) }}</td>
                        <td>
                          <strong>{{ log.actor_name || `Admin #${log.actor_id ?? '—'}` }}</strong>
                        </td>
                        <td><span class="mono">{{ auditActionLabel(log.action) }}</span></td>
                        <td>{{ log.reason }}</td>
                        <td class="mono">{{ log.ip_address || '—' }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </section>
            </div>

            <!-- TAB 3: WALLET & RECONCILIATION -->
            <div v-else-if="activeTab === 'reconciliation'" class="tab-panel">
              <section class="panel-card">
                <div class="recon-header-row">
                  <h3 class="card-heading">Trạng thái Ví & Liên kết giao dịch của người sáng tác</h3>
                  <button
                    v-if="detail.creator_wallet"
                    type="button"
                    class="btn-load-recon"
                    :disabled="isReconLoading"
                    @click="loadReconciliationDetails(detail.creator_wallet.id)"
                  >
                    <template v-if="isReconLoading">Đang đồng bộ...</template><template v-else><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Tải sổ đối soát chi tiết</template>
                  </button>
                </div>

                <div v-if="detail.creator_wallet" class="wallet-metrics-grid">
                  <div class="w-metric">
                    <span>Số dư ví hiện tại</span>
                    <strong><i class="fa-solid fa-coins" aria-hidden="true"></i> {{ formatCoin(detail.creator_wallet.balance) }} Coin</strong>
                  </div>
                  <div class="w-metric">
                    <span>Số dư khả rút</span>
                    <strong class="text-gold">
                      <i class="fa-solid fa-coins" aria-hidden="true"></i> {{ formatCoin(detail.creator_wallet.withdrawable_balance) }} Coin
                    </strong>
                  </div>
                  <div class="w-metric">
                    <span>Công nợ người sáng tác</span>
                    <strong :class="detail.creator_wallet.debt_balance > 0 ? 'text-danger' : ''">
                      {{ formatCoin(detail.creator_wallet.debt_balance) }} Coin
                    </strong>
                  </div>
                  <div class="w-metric">
                    <span>Giao dịch giữ chỗ / hoàn trả</span>
                    <strong class="mono">
                      Hold #{{ detail.hold_transaction_id }}
                      <template v-if="detail.refund_transaction_id">
                        · Refund #{{ detail.refund_transaction_id }}
                      </template>
                    </strong>
                  </div>
                </div>

                <div
                  v-if="detail.creator_wallet?.needs_withdrawal_reconciliation"
                  class="recon-flag-alert"
                  role="alert"
                >
                  <strong><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Ví đang bị khóa rút tiền để chờ đối soát thủ công:</strong>
                  <span>
                    {{ detail.creator_wallet.reconciliation_reason || 'Phát hiện sai lệch chuỗi sổ cái cần kiểm tra.' }}
                  </span>
                </div>

                <div v-if="reconError" class="inline-error" role="alert">
                  <span><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ reconError }}</span>
                  <button
                    v-if="detail.creator_wallet"
                    type="button"
                    class="btn-retry"
                    @click="loadReconciliationDetails(detail.creator_wallet.id)"
                  >
                    Thử lại
                  </button>
                </div>

                <!-- Loaded Reconciliation Summary & Ledgers -->
                <template v-if="reconciliation">
                  <div class="recon-summary-strip">
                    <span>Tổng DT bán truyện: <strong>{{ formatCoin(reconciliation.revenue_summary.gross_creator_revenue) }} Coin</strong></span>
                    <span>Thu hồi hoàn tiền: <strong>{{ formatCoin(reconciliation.revenue_summary.total_clawback) }} Coin</strong></span>
                    <span>Nợ phát sinh: <strong>{{ formatCoin(reconciliation.revenue_summary.total_debt_incurred) }} Coin</strong></span>
                    <span>Nợ đã khấu trừ: <strong>{{ formatCoin(reconciliation.revenue_summary.total_debt_recovered) }} Coin</strong></span>
                  </div>

                  <!-- Manual Reconciliation Form ONLY when wallet is flagged -->
                  <div
                    v-if="reconciliation.wallet.needs_withdrawal_reconciliation"
                    class="manual-recon-form"
                  >
                    <h4 class="sub-heading">Thực hiện đối soát thủ công mở khóa ví</h4>
                    <div v-if="reconSubmitError" class="inline-error" role="alert">
                      <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ reconSubmitError }}
                    </div>
                    <div class="recon-form-grid">
                      <div class="form-field">
                        <label for="recon-target">Số dư rút được mục tiêu (Coin) *</label>
                        <input
                          id="recon-target"
                          v-model.number="reconTargetCoins"
                          type="number"
                          min="0"
                          :max="reconciliation.wallet.balance"
                          class="field-input"
                          :disabled="isReconSubmitting"
                        />
                      </div>
                      <div class="form-field">
                        <label for="recon-evidence">Mã / Căn cứ đối soát *</label>
                        <input
                          id="recon-evidence"
                          v-model="reconEvidence"
                          type="text"
                          maxlength="255"
                          placeholder="VD: AUDIT-2026-12"
                          class="field-input mono"
                          :disabled="isReconSubmitting"
                        />
                      </div>
                    </div>
                    <div class="form-field">
                      <label for="recon-reason">Lý do điều chỉnh đối soát (tối thiểu 10 ký tự) *</label>
                      <textarea
                        id="recon-reason"
                        v-model="reconReason"
                        rows="2"
                        maxlength="1000"
                        class="field-textarea"
                        placeholder="Giải trình rõ căn cứ xác nhận số dư khả rút thực tế..."
                        :disabled="isReconSubmitting"
                      ></textarea>
                    </div>
                    <div class="recon-form-actions">
                      <button
                        type="button"
                        class="btn-submit-recon"
                        :disabled="isReconSubmitting"
                        @click="submitManualReconciliation"
                      >
                        {{ isReconSubmitting ? 'Đang lưu sổ cái...' : 'Xác nhận đối soát ví' }}
                      </button>
                    </div>
                  </div>

                  <h4 class="sub-heading">
                    Sổ cái số dư rút được gần nhất ({{ reconciliation.withdrawable_ledgers.length }})
                  </h4>
                  <div v-if="reconciliation.withdrawable_ledgers.length === 0" class="muted-empty">
                    Chưa có bút toán trong sổ cái số dư rút được.
                  </div>
                  <div v-else class="audit-table-wrap">
                    <table class="mini-table">
                      <thead>
                        <tr>
                          <th>ID</th>
                          <th>Loại biến động</th>
                          <th>Số lượng</th>
                          <th>Trước <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> Sau</th>
                          <th>Thời gian</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="l in reconciliation.withdrawable_ledgers.slice(0, 10)" :key="l.id">
                          <td class="mono">#{{ l.id }}</td>
                          <td class="mono">{{ withdrawableLedgerLabel(l.type) }}</td>
                          <td>{{ formatCoin(l.amount) }} Coin</td>
                          <td class="mono">
                            {{ formatCoin(l.withdrawable_before) }} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> {{ formatCoin(l.withdrawable_after) }}
                          </td>
                          <td>{{ formatDateTime(l.created_at) }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </template>
              </section>
            </div>
          </template>
        </div>

        <!-- FSM Footer -->
        <footer v-if="detail" class="detail-footer">
          <div class="footer-status-hint">
            <template v-if="!detail.permissions.can_manage">
              <i class="fa-solid fa-lock" aria-hidden="true"></i> Tài khoản quản trị viên hiện tại chỉ có quyền xem, không có quyền chuyển trạng thái yêu cầu.
            </template>
            <template v-else-if="allowedActions.length === 0">
              Trạng thái <strong>{{ formatStatusLabel(detail.status) }}</strong> là trạng thái kết thúc
              — không cho phép chuyển tiếp.
            </template>
            <template v-else>
              Chọn thao tác xử lý hợp lệ theo quy trình chuẩn P4:
            </template>
          </div>

          <div class="footer-buttons">
            <button type="button" class="btn-close-secondary" @click="handleClose">
              Đóng
            </button>

            <button
              v-if="allowedActions.includes('reject')"
              type="button"
              class="btn-fsm danger"
              @click="emit('requestAction', { action: 'reject', detail })"
            >
              <i class="fa-solid fa-xmark" aria-hidden="true"></i> Từ chối yêu cầu
            </button>

            <button
              v-if="allowedActions.includes('start_processing')"
              type="button"
              class="btn-fsm amber"
              @click="emit('requestAction', { action: 'start_processing', detail })"
            >
              <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Tiếp nhận xử lý
            </button>

            <button
              v-if="allowedActions.includes('mark_failed')"
              type="button"
              class="btn-fsm danger"
              @click="emit('requestAction', { action: 'mark_failed', detail })"
            >
              <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Đánh dấu thất bại
            </button>

            <button
              v-if="allowedActions.includes('confirm_paid')"
              type="button"
              class="btn-fsm success"
              @click="emit('requestAction', { action: 'confirm_paid', detail })"
            >
              <i class="fa-solid fa-check" aria-hidden="true"></i> Xác nhận đã thanh toán
            </button>
          </div>
        </footer>
      </div>

      <!-- Explicit Audited Bank Account Reveal Modal -->
      <AdminRevealBankModal
        :is-open="isRevealModalOpen"
        :withdrawal-id="detail?.id ?? null"
        :withdrawal-code="detail?.withdrawal_code ?? ''"
        :bank-name="detail?.bank_name ?? ''"
        :masked-account="detail?.account_number_masked ?? ''"
        @close="isRevealModalOpen = false"
        @revealed="handleRevealed"
      />
    </div>
  </Teleport>
</template>

<style scoped>
.detail-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1100;
  background-color: rgba(5, 9, 18, 0.8);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-md);
}

.detail-modal-card {
  width: 100%;
  max-width: 940px;
  max-height: 92vh;
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow-lg);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.detail-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-md);
  padding: var(--spacing-md) var(--spacing-lg);
  border-bottom: 1px solid var(--color-border);
  background-color: var(--color-bg-elevated);
}

.detail-title {
  margin: 0;
  font-size: var(--font-size-lg);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.code-pill {
  font-family: var(--font-family-mono);
  font-size: var(--font-size-xs);
  color: #fbbf24;
  background-color: rgba(245, 158, 11, 0.14);
  border: 1px solid rgba(245, 158, 11, 0.35);
  padding: 2px 8px;
  border-radius: var(--radius-xs);
}

.header-meta {
  margin-top: 6px;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.meta-dot {
  color: var(--color-text-muted);
}

.close-btn {
  background: transparent;
  border: none;
  color: var(--color-text-muted);
  font-size: 16px;
  cursor: pointer;
  padding: 4px 8px;
  border-radius: var(--radius-sm);
}

.close-btn:hover {
  background-color: var(--color-bg-card);
  color: var(--color-text-primary);
}

.detail-tabs {
  display: flex;
  gap: 4px;
  padding: 0 var(--spacing-lg);
  border-bottom: 1px solid var(--color-border);
  background-color: var(--color-bg-surface);
  overflow-x: auto;
}

.tab-btn {
  padding: 11px 14px;
  background: transparent;
  border: none;
  border-bottom: 2px solid transparent;
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
  white-space: nowrap;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.tab-btn.active {
  color: #fbbf24;
  border-bottom-color: var(--color-warning);
}

.flag-dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  border-radius: 50%;
  background-color: var(--color-danger);
  color: #fff;
  font-size: 10px;
  font-weight: 700;
}

.detail-body {
  padding: var(--spacing-lg);
  overflow-y: auto;
  flex: 1;
}

.state-box {
  padding: var(--spacing-2xl);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 10px;
  color: var(--color-text-secondary);
  font-size: var(--font-size-sm);
}

.state-box.error {
  color: #fca5a5;
}

.spinner {
  width: 24px;
  height: 24px;
  border: 2px solid var(--color-border-subtle);
  border-top-color: var(--color-warning);
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

.inline-error {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  padding: 10px 14px;
  margin-bottom: var(--spacing-md);
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: #fca5a5;
  font-size: var(--font-size-xs);
}

.btn-retry {
  padding: 5px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid rgba(239, 68, 68, 0.45);
  background-color: var(--color-bg-surface);
  color: var(--color-text-primary);
  font-size: var(--font-size-xs);
  cursor: pointer;
}

.tab-panel {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.info-columns {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-md);
}

.panel-card {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.card-heading {
  margin: 0;
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-bold);
  color: #fbbf24;
}

.snapshot-hint {
  margin: 0;
  font-size: var(--font-size-xs);
  color: var(--color-text-muted);
}

.kv-list {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.kv-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-sm);
  font-size: var(--font-size-xs);
  padding-bottom: 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.04);
}

.kv-row:last-child {
  border-bottom: none;
  padding-bottom: 0;
}

.kv-row dt {
  color: var(--color-text-muted);
  white-space: nowrap;
}

.kv-row dd {
  margin: 0;
  text-align: right;
  color: var(--color-text-primary);
  word-break: break-word;
}

.sub-line {
  display: block;
  font-size: 11px;
  color: var(--color-text-secondary);
  margin-top: 2px;
}

.sub-inline {
  color: var(--color-text-secondary);
  margin-left: 4px;
}

.mono {
  font-family: var(--font-family-mono);
}

.mono-amber {
  font-family: var(--font-family-mono);
  color: #fbbf24;
  font-weight: var(--font-weight-bold);
}

.mono-row {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.vnd-highlight {
  font-size: var(--font-size-sm);
  color: var(--color-text-primary);
}

.text-success {
  color: var(--color-success);
}

.text-gold {
  color: var(--color-warning);
}

.text-amber {
  color: #fbbf24;
}

.text-danger {
  color: #f87171;
}

.reason-text {
  color: #fde68a;
  max-width: 280px;
}

.account-reveal-cell {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
}

.masked-box,
.revealed-box {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
}

.masked-number {
  font-size: var(--font-size-sm);
  color: var(--color-text-secondary);
}

.revealed-number {
  font-size: var(--font-size-sm);
  color: #fde68a;
  background-color: rgba(245, 158, 11, 0.14);
  border: 1px solid rgba(245, 158, 11, 0.4);
  padding: 3px 8px;
  border-radius: var(--radius-xs);
}

.revealed-actions {
  display: flex;
  gap: 6px;
}

.btn-reveal {
  padding: 5px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid rgba(245, 158, 11, 0.45);
  background-color: rgba(245, 158, 11, 0.12);
  color: #fbbf24;
  font-size: 11px;
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.btn-reveal:hover {
  background-color: rgba(245, 158, 11, 0.24);
  color: #fff;
}

.btn-copy-xs,
.btn-hide-xs {
  padding: 3px 8px;
  border-radius: var(--radius-xs);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: 11px;
  cursor: pointer;
}

.policy-denied-note {
  font-size: 11px;
  color: var(--color-text-muted);
}

.qr-section {
  margin-top: 6px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.qr-label {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-secondary);
}

.qr-unavailable {
  padding: var(--spacing-md);
  border-radius: var(--radius-md);
  border: 1px dashed var(--color-border-subtle);
  background-color: var(--color-bg-surface);
  color: var(--color-text-muted);
  font-size: var(--font-size-xs);
  text-align: center;
}

/* Timeline & Audit Table */
.muted-empty {
  padding: var(--spacing-md);
  text-align: center;
  color: var(--color-text-muted);
  font-size: var(--font-size-xs);
}

.timeline-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.timeline-item {
  display: flex;
  gap: 12px;
  align-items: flex-start;
}

.timeline-dot {
  width: 10px;
  height: 10px;
  margin-top: 5px;
  border-radius: 50%;
  background-color: var(--color-warning);
  flex-shrink: 0;
}

.timeline-content {
  flex: 1;
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: 10px 12px;
  font-size: var(--font-size-xs);
}

.timeline-top {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.timeline-time {
  color: var(--color-text-muted);
}

.timeline-actor {
  margin-top: 4px;
  color: var(--color-text-secondary);
}

.timeline-reason {
  margin: 6px 0 0;
  color: #fde68a;
}

.audit-table-wrap {
  overflow-x: auto;
}

.mini-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--font-size-xs);
}

.mini-table th,
.mini-table td {
  padding: 8px 10px;
  text-align: left;
  border-bottom: 1px solid var(--color-border);
}

.mini-table th {
  color: var(--color-text-secondary);
  background-color: var(--color-bg-surface);
}

/* Reconciliation */
.recon-header-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-sm);
  flex-wrap: wrap;
}

.btn-load-recon {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid rgba(245, 158, 11, 0.4);
  background-color: rgba(245, 158, 11, 0.12);
  color: #fbbf24;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.wallet-metrics-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-sm);
}

.w-metric {
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--font-size-xs);
}

.w-metric span {
  color: var(--color-text-muted);
}

.recon-flag-alert {
  padding: 10px 12px;
  border-radius: var(--radius-md);
  background-color: var(--color-danger-soft);
  border: 1px solid rgba(239, 68, 68, 0.4);
  color: #fca5a5;
  font-size: var(--font-size-xs);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.recon-summary-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 14px;
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.manual-recon-form {
  background-color: var(--color-bg-surface);
  border: 1px solid rgba(245, 158, 11, 0.4);
  border-radius: var(--radius-md);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.sub-heading {
  margin: 6px 0 0;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
  text-transform: uppercase;
}

.recon-form-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-sm);
}

.form-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--font-size-xs);
}

.field-input,
.field-textarea {
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-sm);
  color: var(--color-text-primary);
  padding: 8px 10px;
  font-size: var(--font-size-xs);
  font-family: var(--font-family-sans);
}

.recon-form-actions {
  display: flex;
  justify-content: flex-end;
}

.btn-submit-recon {
  padding: 8px 16px;
  border-radius: var(--radius-sm);
  border: none;
  background-color: var(--color-warning);
  color: var(--color-text-inverse);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
}

/* Footer */
.detail-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--spacing-md);
  padding: var(--spacing-md) var(--spacing-lg);
  border-top: 1px solid var(--color-border);
  background-color: var(--color-bg);
}

.footer-status-hint {
  font-size: var(--font-size-xs);
  color: var(--color-text-secondary);
}

.footer-buttons {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.btn-close-secondary {
  padding: 8px 14px;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border-subtle);
  background: transparent;
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}

.btn-fsm {
  padding: 8px 16px;
  border-radius: var(--radius-md);
  border: 1px solid transparent;
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
  transition: all var(--transition-fast);
}

.btn-fsm.amber {
  background-color: var(--color-warning);
  color: var(--color-text-inverse);
}

.btn-fsm.success {
  background-color: var(--color-success);
  color: var(--color-text-inverse);
}

.btn-fsm.danger {
  background-color: var(--color-danger-soft);
  border-color: rgba(239, 68, 68, 0.45);
  color: #fca5a5;
}

.btn-fsm.danger:hover {
  background-color: var(--color-danger);
  color: #ffffff;
}

@media (max-width: 820px) {
  .info-columns,
  .wallet-metrics-grid,
  .recon-form-grid {
    grid-template-columns: 1fr;
  }

  .detail-footer {
    flex-direction: column;
    align-items: stretch;
  }

  .footer-buttons {
    justify-content: flex-end;
  }
}
</style>
