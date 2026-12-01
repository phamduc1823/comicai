export type WithdrawalStatus =
  | 'pending'
  | 'processing'
  | 'paid'
  | 'rejected'
  | 'cancelled'
  | 'failed'

export interface CreatorBankAccountSummary {
  id: number
  bank_name: string
  bank_code: string | null
  account_holder_name: string
  account_number_last4: string
  account_number_masked: string
  branch: string | null
  has_qr_image: boolean
  qr_image_url: string | null
  is_default: boolean
  created_at: string | null
  updated_at: string | null
}

/**
 * Strictly used only when owner opens the edit bank account form.
 * Never render `account_number` in lists or withdrawal detail views.
 */
export interface CreatorBankAccountDetail extends CreatorBankAccountSummary {
  account_number: string
}

export interface CreatorWithdrawalBalance {
  wallet_balance_coins: number
  withdrawable_balance_coins: number
  eligible_coins: number
  eligible_vnd: number
  debt_balance_coins: number
  needs_withdrawal_reconciliation: boolean
  exchange_rate: number
  min_withdrawal_vnd: number
  fee_vnd: number
  quick_amounts_vnd: number[]
  pending_coins: number
  pending_vnd: number
  processing_coins: number
  processing_vnd: number
  total_paid_coins: number
  total_paid_vnd: number
  active_requests_count: number
  max_active_requests: number
  can_withdraw: boolean
  block_reason: string | null
  default_bank_account: CreatorBankAccountSummary | null
}

export interface CreatorWithdrawalSummary {
  id: number
  withdrawal_code: string
  bank_account_id: number | null
  bank_name: string
  bank_code: string | null
  account_holder_name: string
  account_number_last4: string
  account_number_masked: string
  branch: string | null
  has_qr_image: boolean
  amount_vnd: number
  amount_coin: number
  exchange_rate: number
  fee_vnd: number
  net_amount_vnd: number
  status: WithdrawalStatus
  can_cancel: boolean
  reason: string | null
  bank_transaction_reference: string | null
  processed_at: string | null
  paid_at: string | null
  rejected_at: string | null
  failed_at: string | null
  cancelled_at: string | null
  created_at: string | null
  updated_at: string | null
}

export interface CreatorWithdrawalStatusHistoryItem {
  id: number
  old_status: WithdrawalStatus | null
  new_status: WithdrawalStatus
  actor_id: number | null
  actor_role: string
  reason: string | null
  created_at: string | null
}

/**
 * Sanitized creator withdrawal detail model (intentionally excludes plaintext account_number
 * and internal metadata so UI never renders sensitive or internal fields).
 */
export interface CreatorWithdrawalDetail extends CreatorWithdrawalSummary {
  qr_image_url: string | null
  bank_error_code: string | null
  status_histories: CreatorWithdrawalStatusHistoryItem[]
}

export interface WithdrawalPaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

export interface CreatorWithdrawalListResponse {
  status: string
  data: CreatorWithdrawalSummary[]
  meta: WithdrawalPaginationMeta
}

export interface BankAccountFormPayload {
  bank_name: string
  bank_code?: string | null
  account_holder_name: string
  account_number: string
  branch?: string | null
  is_default: boolean
  qr_image?: File | null
  remove_qr?: boolean
}

/**
 * Strictly whitelisted payload accepted by StoreCreatorWithdrawalRequest.
 * Never includes amount_coin, user_id, wallet_id, status, or rate/fee fields.
 */
export interface CreateWithdrawalPayload {
  amount_vnd: number
  bank_account_id: number
  note?: string | null
}
