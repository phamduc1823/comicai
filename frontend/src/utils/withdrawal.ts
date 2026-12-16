import {
  getErrorMessage,
  getRetryAfterSeconds,
  isAxiosError,
} from '@/services/httpClient'
import type { WithdrawalStatus } from '@/types/withdrawal'

export function formatCoin(value: number | null | undefined): string {
  const num = Number(value ?? 0)
  return new Intl.NumberFormat('vi-VN').format(Number.isFinite(num) ? num : 0)
}

export function formatVnd(value: number | null | undefined): string {
  const num = Number(value ?? 0)
  return `${new Intl.NumberFormat('vi-VN').format(Number.isFinite(num) ? num : 0)} VNĐ`
}

export function formatDateTime(iso: string | null | undefined): string {
  if (!iso) return '—'
  try {
    const d = new Date(iso)
    if (isNaN(d.getTime())) return iso
    return d.toLocaleString('vi-VN', {
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    })
  } catch {
    return iso
  }
}

export interface WithdrawalStatusMeta {
  label: string
  icon: string
  variant: 'warning' | 'primary' | 'success' | 'danger' | 'neutral'
}

export function getWithdrawalStatusMeta(status: WithdrawalStatus | string): WithdrawalStatusMeta {
  switch (status) {
    case 'pending':
      return { label: 'Chờ tiếp nhận', icon: 'fa-solid fa-hourglass-half', variant: 'warning' }
    case 'processing':
      return { label: 'Đang xử lý', icon: 'fa-solid fa-rotate-right', variant: 'primary' }
    case 'paid':
      return { label: 'Đã thanh toán', icon: 'fa-solid fa-check', variant: 'success' }
    case 'rejected':
      return { label: 'Bị từ chối', icon: 'fa-solid fa-xmark', variant: 'danger' }
    case 'cancelled':
      return { label: 'Đã hủy', icon: 'fa-solid fa-ban', variant: 'neutral' }
    case 'failed':
      return { label: 'Chuyển khoản thất bại', icon: 'fa-solid fa-exclamation', variant: 'danger' }
    default:
      return { label: String(status || 'Không xác định'), icon: 'fa-solid fa-circle-question', variant: 'neutral' }
  }
}

export function generateIdempotencyKey(prefix = 'cw'): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return `${prefix}_${crypto.randomUUID().replace(/-/g, '')}`.slice(0, 64)
  }
  const rand = Math.random().toString(36).slice(2, 14)
  return `${prefix}_${Date.now().toString(36)}_${rand}`.slice(0, 64)
}

/**
 * Validate QR image file before upload (matches StoreCreatorBankAccountRequest rules).
 */
export function validateQrFile(file: File | null | undefined, maxKb = 2048): string | null {
  if (!file) return null
  const allowedTypes = ['image/jpeg', 'image/png', 'image/webp']
  if (!allowedTypes.includes(file.type)) {
    return 'Ảnh QR chỉ hỗ trợ định dạng JPG, PNG hoặc WEBP.'
  }
  if (file.size > maxKb * 1024) {
    return `Kích thước ảnh QR không được vượt quá ${Math.round(maxKb / 1024)}MB.`
  }
  return null
}

/**
 * Normalize HTTP API errors into clean, user-friendly Vietnamese messages without leaking internals.
 */
export function mapWithdrawalApiError(error: unknown, fallback = 'Đã có lỗi xảy ra. Vui lòng thử lại.'): string {
  if (isAxiosError<{ message?: string }>(error)) {
    const status = error.response?.status
    if (!error.response) {
      return 'Mất kết nối hoặc hết thời gian chờ phản hồi. Bạn có thể bấm thử lại an toàn.'
    }
    if (status === 401) {
      return 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại để tiếp tục.'
    }
    if (status === 403) {
      return error.response.data?.message || 'Bạn không có quyền thực hiện thao tác này.'
    }
    if (status === 404) {
      return error.response.data?.message || 'Không tìm thấy dữ liệu yêu cầu rút tiền hoặc tài khoản ngân hàng.'
    }
    if (status === 429) {
      const retryAfter = getRetryAfterSeconds(error)
      return retryAfter
        ? `Bạn thao tác quá nhanh. Vui lòng thử lại sau ${retryAfter} giây.`
        : 'Bạn gửi quá nhiều yêu cầu. Vui lòng chờ giây lát rồi thử lại.'
    }
    if (status && status >= 500) {
      return 'Hệ thống đang gặp sự cố tạm thời. Vui lòng thử lại sau ít phút.'
    }
    if (status === 422) {
      return error.response.data?.message || 'Dữ liệu không hợp lệ hoặc không thỏa điều kiện rút tiền.'
    }
  }
  return getErrorMessage(error, fallback)
}
