import type { WithdrawalPaginationMeta, WithdrawalStatus } from '@/types/withdrawal'

export interface AdminWithdrawalActorRef {
  id: number
  name: string
  email?: string
}

export interface AdminWithdrawalStats {
  total_requests: number
  total_requested_amount_vnd: number
  pending_count: number
  pending_amount_vnd: number
  processing_count: number
  processing_amount_vnd: number
  paid_count: number
  paid_amount_vnd: number
  rejected_count: number
  rejected_amount_vnd?: number
  cancelled_count: number
  cancelled_amount_vnd?: number
  failed_count: number
  failed_amount_vnd?: number
}

export interface AdminWithdrawalSummary {
  id: number
  withdrawal_code: string
  creator_id: number
  creator: AdminWithdrawalActorRef | null
  amount_vnd: number
  amount_coin: number
  exchange_rate: number
  fee_vnd: number
  net_amount_vnd: number
  status: WithdrawalStatus
  bank_name: string
  bank_code: string | null
  account_holder_name: string
  account_number_masked: string
  account_number_last4: string
  branch: string | null
  has_qr_image: boolean
  qr_image_url: string | null
  created_at: string | null
  processed_at: string | null
  paid_at: string | null
  rejected_at: string | null
  failed_at: string | null
  cancelled_at: string | null
  processed_by: AdminWithdrawalActorRef | null
  paid_by: AdminWithdrawalActorRef | null
  rejected_by: AdminWithdrawalActorRef | null
  failed_by: AdminWithdrawalActorRef | null
}

export interface AdminWithdrawalStatusHistoryItem {
  id: number
  old_status: WithdrawalStatus | null
  new_status: WithdrawalStatus
  actor_id: number | null
  actor_role: string
  actor_name: string | null
  reason: string | null
  metadata: Record<string, unknown> | null
  created_at: string | null
}

export interface AdminWithdrawalSensitiveAccessLogItem {
  id: number
  action: string
  actor_id: number | null
  actor_role: string
  actor_name: string | null
  reason: string
  ip_address: string | null
  metadata: Record<string, unknown> | null
  created_at: string | null
}

export interface AdminCreatorWalletSnapshot {
  id: number
  balance: number
  withdrawable_balance: number
  debt_balance: number
  needs_withdrawal_reconciliation: boolean
  reconciliation_reason: string | null
}

export interface AdminWithdrawalPermissions {
  can_reveal_bank_account: boolean
  can_view_qr: boolean
  can_manage: boolean
}

/**
 * Admin withdrawal detail model.
 * Account number is strictly masked (`account_number_masked`) by default;
 * plaintext is NEVER included in detail state.
 */
export interface AdminWithdrawalDetail extends AdminWithdrawalSummary {
  reason: string | null
  bank_transaction_reference: string | null
  bank_error_code: string | null
  hold_transaction_id: number
  refund_transaction_id: number | null
  creator_wallet: AdminCreatorWalletSnapshot | null
  permissions: AdminWithdrawalPermissions
  status_histories: AdminWithdrawalStatusHistoryItem[]
  sensitive_access_logs: AdminWithdrawalSensitiveAccessLogItem[]
}

export interface AdminWithdrawalListResponse {
  status: string
  data: AdminWithdrawalSummary[]
  stats: AdminWithdrawalStats
  meta: WithdrawalPaginationMeta
}

/**
 * Ephemeral response from `POST /api/admin/withdrawals/{id}/reveal-bank-account`.
 * Must NEVER be written to localStorage, sessionStorage, Pinia persistent state, or console logs.
 */
export interface AdminRevealedBankAccount {
  withdrawal_id: number
  withdrawal_code: string
  bank_name: string
  account_holder_name: string
  account_number: string
  account_number_masked: string
  branch: string | null
  audit_log_id: number
}

export interface AdminWalletReconciliationLedgerItem {
  id: number
  wallet_id: number
  user_id: number
  coin_transaction_id: number | null
  type: string
  amount: number
  withdrawable_before: number
  withdrawable_after: number
  description: string | null
  created_at: string | null
}

export interface AdminWalletReconciliationTransactionItem {
  id: number
  type: string
  amount: number
  balance_before: number
  balance_after: number
  description: string | null
  created_at: string | null
}

export interface AdminWalletReconciliationDetail {
  wallet: {
    id: number
    user_id: number
    balance: number
    withdrawable_balance: number
    debt_balance: number
    needs_withdrawal_reconciliation: boolean
    reconciliation_reason: string | null
    user: {
      id: number
      name: string
      email: string
      role: string
      is_active: boolean
    } | null
  }
  revenue_summary: {
    gross_creator_revenue: number
    total_debt_incurred: number
    total_debt_recovered: number
    total_clawback: number
    total_revenue_tx: number
    total_clawback_tx: number
  }
  recent_transactions: AdminWalletReconciliationTransactionItem[]
  withdrawable_ledgers: AdminWalletReconciliationLedgerItem[]
}

export interface AdminConfirmPaidPayload {
  bank_transaction_reference?: string | null
  note?: string | null
}

export interface AdminRejectWithdrawalPayload {
  reason: string
}

export interface AdminMarkFailedPayload {
  reason: string
  bank_error_code?: string | null
  metadata?: {
    bank_channel?: string
    bank_reference?: string
    verified_at?: string
  }
}

export interface AdminRevealBankAccountPayload {
  reason: string
}

export interface AdminReconcileWalletPayload {
  target_withdrawable_balance: number
  reason: string
  evidence_reference: string
}
