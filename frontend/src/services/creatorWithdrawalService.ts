import { httpClient } from '@/services/httpClient'
import type {
  BankAccountFormPayload,
  CreateWithdrawalPayload,
  CreatorBankAccountDetail,
  CreatorBankAccountSummary,
  CreatorWithdrawalBalance,
  CreatorWithdrawalDetail,
  CreatorWithdrawalListResponse,
  CreatorWithdrawalStatusHistoryItem,
  WithdrawalStatus,
} from '@/types/withdrawal'

interface ApiDataResponse<T> {
  status: string
  message?: string
  data: T
}

function sanitizeWithdrawalDetail(raw: Record<string, unknown>): CreatorWithdrawalDetail {
  const rawHistories = Array.isArray(raw.status_histories) ? raw.status_histories : []
  const statusHistories: CreatorWithdrawalStatusHistoryItem[] = rawHistories.map((h: any) => ({
    id: Number(h?.id ?? 0),
    old_status: h?.old_status ?? null,
    new_status: String(h?.new_status ?? 'pending') as WithdrawalStatus,
    actor_id: h?.actor_id != null ? Number(h.actor_id) : null,
    actor_role: String(h?.actor_role ?? 'system'),
    reason: h?.reason ?? null,
    created_at: h?.created_at ?? null,
  }))

  // Defense-in-depth sanitizer: Backend API detail already strips plaintext account_number,
  // internal metadata, private paths, and sensitive_access_logs.
  return {
    id: Number(raw.id),
    withdrawal_code: String(raw.withdrawal_code ?? ''),
    bank_account_id: raw.bank_account_id != null ? Number(raw.bank_account_id) : null,
    bank_name: String(raw.bank_name ?? ''),
    bank_code: (raw.bank_code as string | null) ?? null,
    account_holder_name: String(raw.account_holder_name ?? ''),
    account_number_last4: String(raw.account_number_last4 ?? ''),
    account_number_masked: String(raw.account_number_masked ?? '**********'),
    branch: (raw.branch as string | null) ?? null,
    has_qr_image: Boolean(raw.has_qr_image),
    qr_image_url: (raw.qr_image_url as string | null) ?? null,
    amount_vnd: Number(raw.amount_vnd ?? 0),
    amount_coin: Number(raw.amount_coin ?? 0),
    exchange_rate: Number(raw.exchange_rate ?? 1000),
    fee_vnd: Number(raw.fee_vnd ?? 0),
    net_amount_vnd: Number(raw.net_amount_vnd ?? 0),
    status: String(raw.status ?? 'pending') as WithdrawalStatus,
    can_cancel: Boolean(raw.can_cancel),
    reason: (raw.reason as string | null) ?? null,
    bank_transaction_reference: (raw.bank_transaction_reference as string | null) ?? null,
    bank_error_code: (raw.bank_error_code as string | null) ?? null,
    processed_at: (raw.processed_at as string | null) ?? null,
    paid_at: (raw.paid_at as string | null) ?? null,
    rejected_at: (raw.rejected_at as string | null) ?? null,
    failed_at: (raw.failed_at as string | null) ?? null,
    cancelled_at: (raw.cancelled_at as string | null) ?? null,
    created_at: (raw.created_at as string | null) ?? null,
    updated_at: (raw.updated_at as string | null) ?? null,
    status_histories: statusHistories,
  }
}

function buildBankAccountFormData(payload: BankAccountFormPayload): FormData {
  const fd = new FormData()
  fd.append('bank_name', payload.bank_name.trim())
  if (payload.bank_code != null && payload.bank_code.trim() !== '') {
    fd.append('bank_code', payload.bank_code.trim())
  }
  fd.append('account_holder_name', payload.account_holder_name.trim())
  fd.append('account_number', payload.account_number.trim())
  if (payload.branch != null && payload.branch.trim() !== '') {
    fd.append('branch', payload.branch.trim())
  }
  fd.append('is_default', payload.is_default ? '1' : '0')
  if (payload.remove_qr) {
    fd.append('remove_qr', '1')
  }
  if (payload.qr_image instanceof File) {
    fd.append('qr_image', payload.qr_image)
  }
  return fd
}

export class CreatorWithdrawalService {
  /**
   * GET /api/creator/withdrawals/balance
   */
  static async getBalance(): Promise<CreatorWithdrawalBalance> {
    const response = await httpClient.get<ApiDataResponse<CreatorWithdrawalBalance>>(
      '/creator/withdrawals/balance'
    )
    return response.data.data
  }

  /**
   * GET /api/creator/bank-accounts (masked account numbers only)
   */
  static async listBankAccounts(): Promise<CreatorBankAccountSummary[]> {
    const response = await httpClient.get<ApiDataResponse<CreatorBankAccountSummary[]>>(
      '/creator/bank-accounts'
    )
    return response.data.data || []
  }

  /**
   * GET /api/creator/bank-accounts/{id} (used exclusively to populate owner's edit form)
   */
  static async getBankAccountDetail(id: number): Promise<CreatorBankAccountDetail> {
    const response = await httpClient.get<ApiDataResponse<CreatorBankAccountDetail>>(
      `/creator/bank-accounts/${id}`
    )
    return response.data.data
  }

  /**
   * POST /api/creator/bank-accounts
   */
  static async createBankAccount(payload: BankAccountFormPayload): Promise<CreatorBankAccountSummary> {
    const formData = buildBankAccountFormData(payload)
    const response = await httpClient.post<ApiDataResponse<CreatorBankAccountSummary>>(
      '/creator/bank-accounts',
      formData
    )
    return response.data.data
  }

  /**
   * POST /api/creator/bank-accounts/{id} (supports multipart QR image upload cleanly)
   */
  static async updateBankAccount(
    id: number,
    payload: BankAccountFormPayload
  ): Promise<CreatorBankAccountSummary> {
    const formData = buildBankAccountFormData(payload)
    const response = await httpClient.post<ApiDataResponse<CreatorBankAccountSummary>>(
      `/creator/bank-accounts/${id}`,
      formData
    )
    return response.data.data
  }

  /**
   * PUT /api/creator/bank-accounts/{id}/default
   */
  static async setDefaultBankAccount(id: number): Promise<CreatorBankAccountSummary> {
    const response = await httpClient.put<ApiDataResponse<CreatorBankAccountSummary>>(
      `/creator/bank-accounts/${id}/default`
    )
    return response.data.data
  }

  /**
   * DELETE /api/creator/bank-accounts/{id}
   */
  static async deleteBankAccount(id: number): Promise<void> {
    await httpClient.delete(`/creator/bank-accounts/${id}`)
  }

  /**
   * Fetch private QR image securely using authenticated Axios blob request.
   * Caller MUST call URL.revokeObjectURL() when closing/unmounting.
   */
  static async fetchPrivateQrObjectUrl(apiUrl: string): Promise<string> {
    const normalizedEndpoint = apiUrl.replace(/^\/api(?=\/)/, '')
    const response = await httpClient.get<Blob>(normalizedEndpoint, {
      responseType: 'blob',
    })
    return URL.createObjectURL(response.data)
  }

  /**
   * GET /api/creator/withdrawals
   */
  static async listWithdrawals(params?: {
    status?: WithdrawalStatus | 'all' | ''
    page?: number
    per_page?: number
  }): Promise<CreatorWithdrawalListResponse> {
    const query: Record<string, string | number> = {}
    if (params?.status && params.status !== 'all') {
      query.status = params.status
    }
    if (params?.page) {
      query.page = params.page
    }
    if (params?.per_page) {
      query.per_page = params.per_page
    }

    const response = await httpClient.get<CreatorWithdrawalListResponse>('/creator/withdrawals', {
      params: query,
    })
    return response.data
  }

  /**
   * GET /api/creator/withdrawals/{id}
   */
  static async getWithdrawalDetail(id: number): Promise<CreatorWithdrawalDetail> {
    const response = await httpClient.get<ApiDataResponse<Record<string, unknown>>>(
      `/creator/withdrawals/${id}`
    )
    return sanitizeWithdrawalDetail(response.data.data || {})
  }

  /**
   * POST /api/creator/withdrawals
   * Sends ONLY whitelisted fields (`amount_vnd`, `bank_account_id`, optional `note`)
   * plus `X-Idempotency-Key` header for retry safety.
   */
  static async createWithdrawal(
    payload: CreateWithdrawalPayload,
    idempotencyKey: string
  ): Promise<CreatorWithdrawalDetail> {
    const body: Record<string, unknown> = {
      amount_vnd: Math.trunc(payload.amount_vnd),
      bank_account_id: Math.trunc(payload.bank_account_id),
    }
    if (payload.note && payload.note.trim() !== '') {
      body.note = payload.note.trim()
    }

    const response = await httpClient.post<ApiDataResponse<Record<string, unknown>>>(
      '/creator/withdrawals',
      body,
      {
        headers: {
          'X-Idempotency-Key': idempotencyKey,
        },
      }
    )
    return sanitizeWithdrawalDetail(response.data.data || {})
  }

  /**
   * POST /api/creator/withdrawals/{id}/cancel
   */
  static async cancelWithdrawal(id: number, reason?: string | null): Promise<CreatorWithdrawalDetail> {
    const body = reason && reason.trim() !== '' ? { reason: reason.trim() } : {}
    const response = await httpClient.post<ApiDataResponse<Record<string, unknown>>>(
      `/creator/withdrawals/${id}/cancel`,
      body
    )
    return sanitizeWithdrawalDetail(response.data.data || {})
  }
}
