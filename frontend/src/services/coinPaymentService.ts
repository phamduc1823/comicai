import { httpClient } from './httpClient'
import type {
  CoinPaymentOrder,
  CoinPaymentSetting,
  CoinPaymentStats,
  PaginationMeta,
  PaymentOrderStatus,
} from '@/types/payment'

export interface ApiResponse<T> {
  status: 'success' | 'error'
  message?: string
  data: T
  meta?: PaginationMeta
  error_code?: string
}

export class CoinPaymentService {
  /**
   * Create a new payment order after agreeing to policy.
   */
  static async createOrder(
    packageId: string,
    policyAccepted = true,
    policyVersion?: string
  ): Promise<ApiResponse<CoinPaymentOrder>> {
    const response = await httpClient.post<ApiResponse<CoinPaymentOrder>>('/wallet/payment-orders', {
      package_id: packageId,
      policy_accepted: policyAccepted,
      policy_version: policyVersion,
    })
    return response.data
  }

  /**
   * Get authenticated user's payment orders.
   */
  static async getUserOrders(params?: {
    page?: number
    per_page?: number
    status?: PaymentOrderStatus | string
  }): Promise<ApiResponse<CoinPaymentOrder[]>> {
    const response = await httpClient.get<ApiResponse<CoinPaymentOrder[]>>('/wallet/payment-orders', {
      params,
    })
    return response.data
  }

  /**
   * Get specific order details for the user.
   */
  static async getUserOrder(idOrCode: number | string): Promise<ApiResponse<CoinPaymentOrder>> {
    const response = await httpClient.get<ApiResponse<CoinPaymentOrder>>(`/wallet/payment-orders/${idOrCode}`)
    return response.data
  }

  /**
   * Cancel an unconfirmed order.
   */
  static async cancelOrder(id: number): Promise<ApiResponse<CoinPaymentOrder>> {
    const response = await httpClient.post<ApiResponse<CoinPaymentOrder>>(`/wallet/payment-orders/${id}/cancel`)
    return response.data
  }

  /**
   * Mark that user has transferred money (awaiting verification).
   */
  static async markTransferred(id: number): Promise<ApiResponse<CoinPaymentOrder>> {
    const response = await httpClient.post<ApiResponse<CoinPaymentOrder>>(`/wallet/payment-orders/${id}/transferred`)
    return response.data
  }

  // ================= ADMIN APIs =================

  /**
   * Admin: List coin payment orders with filters.
   */
  static async getAdminOrders(params?: {
    page?: number
    per_page?: number
    status?: string
    q?: string
    start_date?: string
    end_date?: string
  }): Promise<ApiResponse<CoinPaymentOrder[]>> {
    const response = await httpClient.get<ApiResponse<CoinPaymentOrder[]>>('/admin/coin-payment-orders', {
      params,
    })
    return response.data
  }

  /**
   * Admin: Get order metrics and stats.
   */
  static async getAdminStats(): Promise<ApiResponse<CoinPaymentStats>> {
    const response = await httpClient.get<ApiResponse<CoinPaymentStats>>('/admin/coin-payment-orders/stats')
    return response.data
  }

  /**
   * Admin: View single order with audit trail.
   */
  static async getAdminOrder(id: number): Promise<ApiResponse<CoinPaymentOrder>> {
    const response = await httpClient.get<ApiResponse<CoinPaymentOrder>>(`/admin/coin-payment-orders/${id}`)
    return response.data
  }

  /**
   * Admin: Confirm order and credit coins.
   */
  static async confirmOrder(
    id: number,
    data: { bank_reference?: string; note?: string }
  ): Promise<ApiResponse<CoinPaymentOrder>> {
    const response = await httpClient.post<ApiResponse<CoinPaymentOrder>>(
      `/admin/coin-payment-orders/${id}/confirm`,
      data
    )
    return response.data
  }

  /**
   * Admin: Reject order with required reason.
   */
  static async rejectOrder(id: number, data: { reason: string }): Promise<ApiResponse<CoinPaymentOrder>> {
    const response = await httpClient.post<ApiResponse<CoinPaymentOrder>>(
      `/admin/coin-payment-orders/${id}/reject`,
      data
    )
    return response.data
  }

  /**
   * Admin: Get payment settings.
   */
  static async getPaymentSettings(): Promise<ApiResponse<CoinPaymentSetting>> {
    const response = await httpClient.get<ApiResponse<CoinPaymentSetting>>('/admin/settings/payment')
    return response.data
  }

  /**
   * Admin: Update payment settings.
   */
  static async updatePaymentSettings(
    data: Partial<CoinPaymentSetting>
  ): Promise<ApiResponse<CoinPaymentSetting>> {
    const response = await httpClient.put<ApiResponse<CoinPaymentSetting>>('/admin/settings/payment', data)
    return response.data
  }

  /**
   * Admin: Send test email.
   */
  static async sendTestEmail(email: string): Promise<ApiResponse<null>> {
    const response = await httpClient.post<ApiResponse<null>>('/admin/settings/payment/test-email', { email })
    return response.data
  }
}
