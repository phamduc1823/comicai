export interface CreatorEarningsSummary {
  gross_creator_revenue: number
  refunded_creator_revenue: number
  creator_clawback_amount: number
  creator_debt_created: number
  net_creator_revenue: number
  has_data_inconsistency?: boolean
  current_debt: number
  total_debt_incurred: number
  total_debt_recovered: number
  wallet_balance: number
  currency: string
}

export interface CreatorComicReference {
  id: number
  title: string
  slug: string
  cover_path?: string | null
  cover_url?: string | null
}

export interface CreatorTransactionItem {
  id: number
  type: 'creator_revenue' | 'creator_clawback' | string
  amount: number
  balance_before: number
  balance_after: number
  description: string
  reference_type?: string | null
  reference_id?: number | null
  comic?: CreatorComicReference | null
  created_at: string
}

export interface CreatorDebtItem {
  id: number
  type: 'debt_incurred' | 'debt_recovered' | string
  amount: number
  debt_before: number
  debt_after: number
  description: string
  reference_type?: string | null
  reference_id?: number | null
  comic?: CreatorComicReference | null
  created_at: string
}

export interface CreatorSaleItem {
  id: number
  purchase_id: number
  comic: CreatorComicReference | null
  reader: {
    id: number
    name: string
  } | null
  gross_amount: number
  creator_share_rate: number
  creator_amount: number
  status: 'settled' | 'refunded' | string
  purchased_at: string
}

export interface EarningsFilterParams {
  start_date?: string
  end_date?: string
  page?: number
  per_page?: number
  type?: string
  status?: string
  comic_id?: number
}

export interface EarningsPaginatedMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

export interface EarningsPaginatedResponse<T> {
  status: 'success' | 'error'
  data: T[]
  meta: EarningsPaginatedMeta
}
