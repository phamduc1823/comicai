/**
 * Types for Bank Transfer QR Coin Payment System.
 */

export type PaymentOrderStatus =
  | 'pending'
  | 'awaiting_verification'
  | 'paid'
  | 'expired'
  | 'cancelled'
  | 'rejected'

export interface CoinPaymentOrder {
  id: number
  user_id: number
  order_code: string
  package_id: string
  coin_amount: number
  payment_amount: number
  bank_code: string | null
  bank_bin: string | null
  bank_account_number: string
  bank_account_name: string
  transfer_content: string
  status: PaymentOrderStatus
  qr_url: string | null
  policy_version: string
  policy_accepted_at: string
  expires_at: string
  paid_at: string | null
  verified_by: number | null
  bank_reference: string | null
  rejection_reason: string | null
  created_at: string
  updated_at: string
  user?: {
    id: number
    name: string
    email: string
  }
  verifier?: {
    id: number
    name: string
    email: string
  }
  audits?: CoinPaymentAudit[]
}

export interface CoinPaymentAudit {
  id: number
  payment_order_id: number
  admin_id: number | null
  action: string
  old_status: string | null
  new_status: string
  reason: string | null
  metadata: Record<string, unknown> | null
  created_at: string
  admin?: {
    id: number
    name: string
    email: string
  }
}

export interface CoinPaymentSetting {
  id: number
  bank_name: string
  bank_bin: string
  account_number: string
  account_name: string
  qr_image_path: string | null
  email_notification: string | null
  email_notification_enabled: boolean
  qr_expiration_minutes: number
  payment_notice: string | null
  policy_version: string
  policy_content: string | null
  updated_at?: string
}

export interface CoinPaymentStats {
  today_orders_count: number
  pending_count: number
  awaiting_verification_count: number
  paid_count: number
  expired_count: number
  total_confirmed_amount: number
  total_issued_coins: number
}

export interface PaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

/**
 * Centralized mapping for Coin Payment Order statuses.
 * In user-facing UI, 'awaiting_verification' is consistently displayed as
 * 'Giao dịch đang được xử lý' (or 'Đang xử lý' in short form).
 */
export function getCoinPaymentStatusLabel(
  status: PaymentOrderStatus | string,
  short: boolean = false
): { label: string; class: string } {
  switch (status) {
    case 'pending':
      return {
        label: short ? 'Chờ thanh toán' : 'Chờ chuyển khoản',
        class: 'status-pending',
      }
    case 'awaiting_verification':
      return {
        label: short ? 'Đang xử lý' : 'Giao dịch đang được xử lý',
        class: 'status-processing',
      }
    case 'paid':
      return {
        label: short ? 'Thành công' : 'Đã thanh toán',
        class: 'status-paid',
      }
    case 'expired':
      return {
        label: short ? 'Hết hạn' : 'Đã hết hạn',
        class: 'status-expired',
      }
    case 'cancelled':
      return {
        label: 'Đã hủy',
        class: 'status-cancelled',
      }
    case 'rejected':
      return {
        label: 'Bị từ chối',
        class: 'status-rejected',
      }
    default:
      return { label: status, class: '' }
  }
}

/**
 * Check if a payment order is expired based on status or expires_at.
 */
export function isPaymentOrderExpired(order: { status: string; expires_at?: string | null } | null | undefined): boolean {
  if (!order) return false
  if (order.status === 'expired') return true
  if (order.status === 'paid' || order.status === 'cancelled' || order.status === 'rejected') return false
  if (!order.expires_at) return false
  return new Date(order.expires_at).getTime() <= Date.now()
}

/**
 * Check if Admin is allowed to confirm or reject an order.
 * Strictly locked if order is expired or already finalized.
 */
export function canAdminActOnOrder(order: { status: string; expires_at?: string | null } | null | undefined): boolean {
  if (!order) return false
  if (isPaymentOrderExpired(order)) return false
  return order.status === 'pending' || order.status === 'awaiting_verification'
}

