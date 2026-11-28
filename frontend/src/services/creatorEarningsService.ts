import { httpClient } from './httpClient'
import type { ApiResponse } from './walletService'
import type {
  CreatorEarningsSummary,
  CreatorTransactionItem,
  CreatorDebtItem,
  CreatorSaleItem,
  EarningsFilterParams,
  EarningsPaginatedResponse,
} from '@/types/creatorEarnings'

export class CreatorEarningsService {
  /**
   * Fetch authenticated Creator's earnings overview and financial metrics.
   * GET /api/creator/earnings/summary
   */
  static async getSummary(params?: EarningsFilterParams): Promise<ApiResponse<CreatorEarningsSummary>> {
    const response = await httpClient.get<ApiResponse<CreatorEarningsSummary>>(
      '/creator/earnings/summary',
      { params }
    )
    return response.data
  }

  /**
   * Fetch paginated list of earning transactions (creator_revenue, creator_clawback).
   * GET /api/creator/earnings/transactions
   */
  static async getTransactions(
    params?: EarningsFilterParams
  ): Promise<EarningsPaginatedResponse<CreatorTransactionItem>> {
    const response = await httpClient.get<EarningsPaginatedResponse<CreatorTransactionItem>>(
      '/creator/earnings/transactions',
      { params }
    )
    return response.data
  }

  /**
   * Fetch paginated Creator debt ledger history (debt_incurred, debt_recovered).
   * GET /api/creator/earnings/debts
   */
  static async getDebts(
    params?: EarningsFilterParams
  ): Promise<EarningsPaginatedResponse<CreatorDebtItem>> {
    const response = await httpClient.get<EarningsPaginatedResponse<CreatorDebtItem>>(
      '/creator/earnings/debts',
      { params }
    )
    return response.data
  }

  /**
   * Fetch paginated VIP comic sales history for this Creator's comics.
   * GET /api/creator/earnings/sales
   */
  static async getSales(
    params?: EarningsFilterParams
  ): Promise<EarningsPaginatedResponse<CreatorSaleItem>> {
    const response = await httpClient.get<EarningsPaginatedResponse<CreatorSaleItem>>(
      '/creator/earnings/sales',
      { params }
    )
    return response.data
  }
}
