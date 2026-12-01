import { httpClient } from '@/services/httpClient'
import type { WithdrawalStatus } from '@/types/withdrawal'
import type {
  AdminConfirmPaidPayload,
  AdminCreatorWalletSnapshot,
  AdminMarkFailedPayload,
  AdminReconcileWalletPayload,
  AdminRejectWithdrawalPayload,
  AdminRevealBankAccountPayload,
  AdminRevealedBankAccount,
  AdminWalletReconciliationDetail,
  AdminWithdrawalActorRef,
  AdminWithdrawalDetail,
  AdminWithdrawalListResponse,
  AdminWithdrawalPermissions,
  AdminWithdrawalSensitiveAccessLogItem,
  AdminWithdrawalStats,
  AdminWithdrawalStatusHistoryItem,
  AdminWithdrawalSummary,
} from '@/types/adminWithdrawal'

interface ApiDataResponse<T> {
  status: string
  message?: string
  data: T
}

function parseActorRef(raw: unknown): AdminWithdrawalActorRef | null {
  if (!raw || typeof raw !== 'object') return null
  const r = raw as Record<string, unknown>
  if (r.id == null) return null
  return {
    id: Number(r.id),
    name: String(r.name ?? ''),
    email: typeof r.email === 'string' ? r.email : undefined,
  }
}

/**
 * Defense-in-depth sanitizer for Admin withdrawal list items.
 * Never copies plaintext `account_number`, `account_number_encrypted`, or `qr_image_path`.
 */
export function sanitizeAdminWithdrawalSummary(raw: Record<string, unknown>): AdminWithdrawalSummary {
  return {
    id: Number(raw.id ?? 0),
    withdrawal_code: String(raw.withdrawal_code ?? ''),
    creator_id: Number(raw.creator_id ?? 0),
    creator: parseActorRef(raw.creator),
    amount_vnd: Number(raw.amount_vnd ?? 0),
    amount_coin: Number(raw.amount_coin ?? 0),
    exchange_rate: Number(raw.exchange_rate ?? 1000),
    fee_vnd: Number(raw.fee_vnd ?? 0),
    net_amount_vnd: Number(raw.net_amount_vnd ?? 0),
    status: String(raw.status ?? 'pending') as WithdrawalStatus,
    bank_name: String(raw.bank_name ?? ''),
    bank_code: (raw.bank_code as string | null) ?? null,
    account_holder_name: String(raw.account_holder_name ?? ''),
    account_number_masked: String(raw.account_number_masked ?? '**********'),
    account_number_last4: String(raw.account_number_last4 ?? ''),
    branch: (raw.branch as string | null) ?? null,
    has_qr_image: Boolean(raw.has_qr_image),
    qr_image_url: (raw.qr_image_url as string | null) ?? null,
    created_at: (raw.created_at as string | null) ?? null,
    processed_at: (raw.processed_at as string | null) ?? null,
    paid_at: (raw.paid_at as string | null) ?? null,
    rejected_at: (raw.rejected_at as string | null) ?? null,
    failed_at: (raw.failed_at as string | null) ?? null,
    cancelled_at: (raw.cancelled_at as string | null) ?? null,
    processed_by: parseActorRef(raw.processed_by),
    paid_by: parseActorRef(raw.paid_by),
    rejected_by: parseActorRef(raw.rejected_by),
    failed_by: parseActorRef(raw.failed_by),
  }
}

/**
 * Defense-in-depth sanitizer for Admin withdrawal detail responses.
 * Account number remains strictly masked (`account_number_masked`); plaintext `account_number`
 * is ONLY obtained transiently from `revealBankAccount()`.
 */
export function sanitizeAdminWithdrawalDetail(raw: Record<string, unknown>): AdminWithdrawalDetail {
  const summary = sanitizeAdminWithdrawalSummary(raw)

  const rawHistories = Array.isArray(raw.status_histories) ? raw.status_histories : []
  const statusHistories: AdminWithdrawalStatusHistoryItem[] = rawHistories.map((h: any) => ({
    id: Number(h?.id ?? 0),
    old_status: (h?.old_status as WithdrawalStatus | null) ?? null,
    new_status: String(h?.new_status ?? 'pending') as WithdrawalStatus,
    actor_id: h?.actor_id != null ? Number(h.actor_id) : null,
    actor_role: String(h?.actor_role ?? 'system'),
    actor_name: (h?.actor_name as string | null) ?? null,
    reason: (h?.reason as string | null) ?? null,
    metadata: h?.metadata && typeof h.metadata === 'object' ? (h.metadata as Record<string, unknown>) : null,
    created_at: (h?.created_at as string | null) ?? null,
  }))

  const rawLogs = Array.isArray(raw.sensitive_access_logs) ? raw.sensitive_access_logs : []
  const sensitiveAccessLogs: AdminWithdrawalSensitiveAccessLogItem[] = rawLogs.map((log: any) => ({
    id: Number(log?.id ?? 0),
    action: String(log?.action ?? ''),
    actor_id: log?.actor_id != null ? Number(log.actor_id) : null,
    actor_role: String(log?.actor_role ?? 'admin'),
    actor_name: (log?.actor_name as string | null) ?? null,
    reason: String(log?.reason ?? ''),
    ip_address: (log?.ip_address as string | null) ?? null,
    metadata: log?.metadata && typeof log.metadata === 'object' ? (log.metadata as Record<string, unknown>) : null,
    created_at: (log?.created_at as string | null) ?? null,
  }))

  let creatorWallet: AdminCreatorWalletSnapshot | null = null
  if (raw.creator_wallet && typeof raw.creator_wallet === 'object') {
    const w = raw.creator_wallet as Record<string, unknown>
    creatorWallet = {
      id: Number(w.id ?? 0),
      balance: Number(w.balance ?? 0),
      withdrawable_balance: Number(w.withdrawable_balance ?? 0),
      debt_balance: Number(w.debt_balance ?? 0),
      needs_withdrawal_reconciliation: Boolean(w.needs_withdrawal_reconciliation),
      reconciliation_reason: (w.reconciliation_reason as string | null) ?? null,
    }
  }

  const rawPerms =
    raw.permissions && typeof raw.permissions === 'object'
      ? (raw.permissions as Record<string, unknown>)
      : null

  const permissions: AdminWithdrawalPermissions = {
    can_reveal_bank_account: rawPerms ? Boolean(rawPerms.can_reveal_bank_account) : true,
    can_view_qr: rawPerms ? Boolean(rawPerms.can_view_qr) : true,
    can_manage: rawPerms ? Boolean(rawPerms.can_manage) : true,
  }

  return {
    ...summary,
    reason: (raw.reason as string | null) ?? null,
    bank_transaction_reference: (raw.bank_transaction_reference as string | null) ?? null,
    bank_error_code: (raw.bank_error_code as string | null) ?? null,
    hold_transaction_id: Number(raw.hold_transaction_id ?? 0),
    refund_transaction_id: raw.refund_transaction_id != null ? Number(raw.refund_transaction_id) : null,
    creator_wallet: creatorWallet,
    permissions,
    status_histories: statusHistories,
    sensitive_access_logs: sensitiveAccessLogs,
  }
}

function sanitizeAdminStats(raw: Record<string, unknown> | undefined | null): AdminWithdrawalStats {
  const s = raw || {}
  return {
    total_requests: Number(s.total_requests ?? 0),
    total_requested_amount_vnd: Number(s.total_requested_amount_vnd ?? 0),
    pending_count: Number(s.pending_count ?? 0),
    pending_amount_vnd: Number(s.pending_amount_vnd ?? 0),
    processing_count: Number(s.processing_count ?? 0),
    processing_amount_vnd: Number(s.processing_amount_vnd ?? 0),
    paid_count: Number(s.paid_count ?? 0),
    paid_amount_vnd: Number(s.paid_amount_vnd ?? 0),
    rejected_count: Number(s.rejected_count ?? 0),
    rejected_amount_vnd: Number(s.rejected_amount_vnd ?? 0),
    cancelled_count: Number(s.cancelled_count ?? 0),
    cancelled_amount_vnd: Number(s.cancelled_amount_vnd ?? 0),
    failed_count: Number(s.failed_count ?? 0),
    failed_amount_vnd: Number(s.failed_amount_vnd ?? 0),
  }
}

/**
 * Check whether an Admin FSM transition is valid according to P4 State Machine:
 * - pending -> processing
 * - pending -> rejected
 * - processing -> paid
 * - processing -> failed
 */
export type AdminWithdrawalTransitionAction =
  | 'start_processing'
  | 'reject'
  | 'confirm_paid'
  | 'mark_failed'

export function getAllowedAdminTransitions(
  status: WithdrawalStatus,
  canManage = true
): AdminWithdrawalTransitionAction[] {
  if (!canManage) return []
  if (status === 'pending') {
    return ['start_processing', 'reject']
  }
  if (status === 'processing') {
    return ['confirm_paid', 'mark_failed']
  }
  return []
}

export class AdminWithdrawalService {
  /**
   * GET /api/admin/withdrawals
   */
  static async listWithdrawals(params?: {
    status?: WithdrawalStatus | 'all' | ''
    creator_id?: number | string
    q?: string
    start_date?: string
    end_date?: string
    page?: number
    per_page?: number
  }): Promise<AdminWithdrawalListResponse> {
    const query: Record<string, string | number> = {}
    if (params?.status && params.status !== 'all') {
      query.status = params.status
    }
    if (params?.creator_id !== undefined && params.creator_id !== '') {
      query.creator_id = params.creator_id
    }
    if (params?.q && params.q.trim() !== '') {
      query.q = params.q.trim()
    }
    if (params?.start_date) {
      query.start_date = params.start_date
    }
    if (params?.end_date) {
      query.end_date = params.end_date
    }
    if (params?.page) {
      query.page = params.page
    }
    if (params?.per_page) {
      query.per_page = params.per_page
    }

    const response = await httpClient.get<{
      status: string
      data: Record<string, unknown>[]
      stats: Record<string, unknown>
      meta: AdminWithdrawalListResponse['meta']
    }>('/admin/withdrawals', { params: query })

    return {
      status: response.data.status,
      data: Array.isArray(response.data.data)
        ? response.data.data.map(sanitizeAdminWithdrawalSummary)
        : [],
      stats: sanitizeAdminStats(response.data.stats),
      meta: response.data.meta || {
        current_page: 1,
        last_page: 1,
        per_page: params?.per_page ?? 20,
        total: 0,
      },
    }
  }

  /**
   * GET /api/admin/withdrawals/{id}
   */
  static async getWithdrawalDetail(id: number): Promise<AdminWithdrawalDetail> {
    const response = await httpClient.get<ApiDataResponse<Record<string, unknown>>>(
      `/admin/withdrawals/${id}`
    )
    return sanitizeAdminWithdrawalDetail(response.data.data || {})
  }

  /**
   * POST /api/admin/withdrawals/{id}/reveal-bank-account
   * Audited endpoint; caller MUST hold returned plaintext strictly in transient memory
   * and NEVER persist to localStorage, sessionStorage, or logs.
   */
  static async revealBankAccount(
    id: number,
    payload: AdminRevealBankAccountPayload
  ): Promise<AdminRevealedBankAccount> {
    const body = {
      reason: payload.reason.trim(),
    }
    const response = await httpClient.post<ApiDataResponse<AdminRevealedBankAccount>>(
      `/admin/withdrawals/${id}/reveal-bank-account`,
      body
    )
    return response.data.data
  }

  /**
   * GET /api/admin/withdrawals/{id}/qr
   * Fetch private snapshot QR securely via authenticated Blob.
   * Caller MUST call URL.revokeObjectURL() on cleanup.
   */
  static async fetchPrivateQrObjectUrl(idOrUrl: number | string): Promise<string> {
    const endpoint =
      typeof idOrUrl === 'number'
        ? `/admin/withdrawals/${idOrUrl}/qr`
        : idOrUrl.replace(/^\/api(?=\/)/, '')

    const response = await httpClient.get<Blob>(endpoint, {
      responseType: 'blob',
    })
    return URL.createObjectURL(response.data)
  }

  /**
   * POST /api/admin/withdrawals/{id}/start-processing (pending -> processing)
   */
  static async startProcessing(
    id: number,
    idempotencyKey: string
  ): Promise<{ message: string; data: AdminWithdrawalDetail }> {
    const response = await httpClient.post<ApiDataResponse<Record<string, unknown>>>(
      `/admin/withdrawals/${id}/start-processing`,
      {},
      {
        headers: {
          'X-Idempotency-Key': idempotencyKey,
        },
      }
    )
    return {
      message: response.data.message || 'Đã tiếp nhận và chuyển yêu cầu sang đang xử lý.',
      data: sanitizeAdminWithdrawalDetail(response.data.data || {}),
    }
  }

  /**
   * POST /api/admin/withdrawals/{id}/confirm-paid (processing -> paid; does NOT deduct coins again)
   */
  static async confirmPaid(
    id: number,
    payload: AdminConfirmPaidPayload,
    idempotencyKey: string
  ): Promise<{ message: string; data: AdminWithdrawalDetail }> {
    const body: Record<string, string> = {}
    if (payload.bank_transaction_reference && payload.bank_transaction_reference.trim() !== '') {
      body.bank_transaction_reference = payload.bank_transaction_reference.trim()
    }
    if (payload.note && payload.note.trim() !== '') {
      body.note = payload.note.trim()
    }

    const response = await httpClient.post<ApiDataResponse<Record<string, unknown>>>(
      `/admin/withdrawals/${id}/confirm-paid`,
      body,
      {
        headers: {
          'X-Idempotency-Key': idempotencyKey,
        },
      }
    )
    return {
      message: response.data.message || 'Đã xác nhận chuyển khoản thành công.',
      data: sanitizeAdminWithdrawalDetail(response.data.data || {}),
    }
  }

  /**
   * POST /api/admin/withdrawals/{id}/reject (pending -> rejected; atomically refunds held coins)
   */
  static async rejectWithdrawal(
    id: number,
    payload: AdminRejectWithdrawalPayload,
    idempotencyKey: string
  ): Promise<{ message: string; data: AdminWithdrawalDetail }> {
    const body = {
      reason: payload.reason.trim(),
    }
    const response = await httpClient.post<ApiDataResponse<Record<string, unknown>>>(
      `/admin/withdrawals/${id}/reject`,
      body,
      {
        headers: {
          'X-Idempotency-Key': idempotencyKey,
        },
      }
    )
    return {
      message: response.data.message || 'Đã từ chối yêu cầu rút tiền và hoàn lại Coin.',
      data: sanitizeAdminWithdrawalDetail(response.data.data || {}),
    }
  }

  /**
   * POST /api/admin/withdrawals/{id}/mark-failed (processing -> failed; atomically refunds held coins)
   */
  static async markFailed(
    id: number,
    payload: AdminMarkFailedPayload,
    idempotencyKey: string
  ): Promise<{ message: string; data: AdminWithdrawalDetail }> {
    const body: Record<string, unknown> = {
      reason: payload.reason.trim(),
    }
    if (payload.bank_error_code && payload.bank_error_code.trim() !== '') {
      body.bank_error_code = payload.bank_error_code.trim()
    }
    if (payload.metadata) {
      const cleanMeta: Record<string, string> = {}
      if (payload.metadata.bank_channel?.trim()) {
        cleanMeta.bank_channel = payload.metadata.bank_channel.trim()
      }
      if (payload.metadata.bank_reference?.trim()) {
        cleanMeta.bank_reference = payload.metadata.bank_reference.trim()
      }
      if (payload.metadata.verified_at?.trim()) {
        cleanMeta.verified_at = payload.metadata.verified_at.trim()
      }
      if (Object.keys(cleanMeta).length > 0) {
        body.metadata = cleanMeta
      }
    }

    const response = await httpClient.post<ApiDataResponse<Record<string, unknown>>>(
      `/admin/withdrawals/${id}/mark-failed`,
      body,
      {
        headers: {
          'X-Idempotency-Key': idempotencyKey,
        },
      }
    )
    return {
      message: response.data.message || 'Đã đánh dấu giao dịch thất bại và hoàn lại Coin.',
      data: sanitizeAdminWithdrawalDetail(response.data.data || {}),
    }
  }

  /**
   * GET /api/admin/wallets/{walletId}/withdrawal-reconciliation
   */
  static async getWalletReconciliation(walletId: number): Promise<AdminWalletReconciliationDetail> {
    const response = await httpClient.get<ApiDataResponse<AdminWalletReconciliationDetail>>(
      `/admin/wallets/${walletId}/withdrawal-reconciliation`
    )
    return response.data.data
  }

  /**
   * POST /api/admin/wallets/{walletId}/withdrawal-reconciliation
   */
  static async reconcileWallet(
    walletId: number,
    payload: AdminReconcileWalletPayload,
    idempotencyKey: string
  ): Promise<{
    message: string
    data: {
      wallet_id: number
      balance: number
      withdrawable_balance: number
      needs_withdrawal_reconciliation: boolean
      ledger_id: number
    }
  }> {
    const body = {
      target_withdrawable_balance: Math.trunc(payload.target_withdrawable_balance),
      reason: payload.reason.trim(),
      evidence_reference: payload.evidence_reference.trim(),
    }
    const response = await httpClient.post<
      ApiDataResponse<{
        wallet_id: number
        balance: number
        withdrawable_balance: number
        needs_withdrawal_reconciliation: boolean
        ledger_id: number
      }>
    >(`/admin/wallets/${walletId}/withdrawal-reconciliation`, body, {
      headers: {
        'X-Idempotency-Key': idempotencyKey,
      },
    })
    return {
      message:
        response.data.message ||
        'Đã đối soát số dư đủ điều kiện rút và ghi nhận sổ cái kiểm toán thành công.',
      data: response.data.data,
    }
  }
}
