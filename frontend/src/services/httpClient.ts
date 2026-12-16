import axios, { type AxiosError } from 'axios'
import type { ApiValidationErrorResponse } from '@/types/auth'

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL || '/api'

/**
 * Socket ID provider callback for Laravel Echo integration.
 * Avoids circular dependencies between Echo and HttpClient.
 */
let socketIdProvider: (() => string | undefined) | null = null

export function setSocketIdProvider(provider: (() => string | undefined) | null): void {
  socketIdProvider = provider
}

/**
 * Unified Axios instance configured for Laravel Sanctum SPA authentication.
 * Uses withCredentials: true to send and receive SPA session cookies.
 * Configured with XSRF tokens supported in Axios ^1.21.0.
 */
export const httpClient = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  withCredentials: true,
  withXSRFToken: true,
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
})

// Request interceptor to handle root endpoints (like /sanctum/csrf-cookie) and multipart FormData
httpClient.interceptors.request.use((config) => {
  // If requesting /sanctum, point directly to root to bypass /api baseURL
  if (config.url?.startsWith('/sanctum')) {
    config.baseURL = ''
  } else if (config.baseURL && config.url?.startsWith(config.baseURL)) {
    // If URL already includes baseURL, strip it to avoid duplication (/api/api/...)
    config.url = config.url.slice(config.baseURL.length) || '/'
  }

  // If payload is FormData, remove default application/json header so Axios/browser
  // automatically generates 'multipart/form-data; boundary=...' with the correct boundary parameter.
  if (typeof FormData !== 'undefined' && config.data instanceof FormData && config.headers) {
    delete config.headers['Content-Type']
    delete config.headers['content-type']
  }

  // Attach X-Socket-ID header when Echo is connected and has a valid socket ID
  if (socketIdProvider && config.headers) {
    try {
      const socketId = socketIdProvider()
      if (socketId) {
        config.headers['X-Socket-ID'] = socketId
      }
    } catch {
      // Continue without socket ID on any provider error
    }
  }

  return config
})

function isCsrfCookieRequest(config?: { url?: string; baseURL?: string }): boolean {
  if (!config?.url) return false

  // Strip query string and hash fragment
  const cleanUrl = config.url.split('?')[0].split('#')[0]

  // Extract pathname if URL is absolute (contains scheme ://)
  let urlPath = cleanUrl
  const schemeIndex = cleanUrl.indexOf('://')
  if (schemeIndex !== -1) {
    const pathIndex = cleanUrl.indexOf('/', schemeIndex + 3)
    urlPath = pathIndex !== -1 ? cleanUrl.slice(pathIndex) : '/'
  }

  // Normalize urlPath to always have a single leading slash and no trailing slash
  const normalizedUrlPath = '/' + urlPath.replace(/^\/+/, '').replace(/\/+$/, '')

  if (normalizedUrlPath === '/sanctum/csrf-cookie') {
    return true
  }

  // If relative URL and baseURL is provided, check combined full path
  if (!cleanUrl.includes('://') && config.baseURL) {
    const cleanBase = config.baseURL.split('?')[0].split('#')[0]
    const combined = `${cleanBase}/${urlPath}`
    const normalizedFullPath = '/' + combined.replace(/^\/+/, '').replace(/\/+$/, '').replace(/\/+/g, '/')
    if (normalizedFullPath === '/sanctum/csrf-cookie') {
      return true
    }
  }

  return false
}

// Response interceptor to handle CSRF expiration with a single retry
let sessionEndedHandler: (() => void) | null = null

/** Được gọi khi máy chủ cho biết phiên đăng nhập không còn hiệu lực (401, hoặc 403 do tài khoản bị khóa). */
export function onSessionEnded(handler: () => void): void {
  sessionEndedHandler = handler
}

httpClient.interceptors.response.use(
  (response) => response,
  async (error: AxiosError) => {
    const originalRequest = error.config as (typeof error.config & { _retry?: boolean }) | undefined

    // On 419 (CSRF token mismatch), retry at most once and never retry the CSRF handshake itself
    if (
      error.response?.status === 419 &&
      originalRequest &&
      !originalRequest._retry &&
      !isCsrfCookieRequest(originalRequest)
    ) {
      originalRequest._retry = true
      try {
        await httpClient.get('/sanctum/csrf-cookie', { baseURL: '' })
        return httpClient(originalRequest)
      } catch (csrfError) {
        return Promise.reject(csrfError)
      }
    }

    const message = (error.response?.data as { message?: string } | undefined)?.message
    if (
      error.response?.status === 401 ||
      (error.response?.status === 403 && message === 'Tài khoản của bạn đã bị vô hiệu hóa.')
    ) {
      sessionEndedHandler?.()
    }

    return Promise.reject(error)
  }
)

/**
 * Type guard for Axios errors.
 */
export function isAxiosError<T = any>(error: unknown): error is AxiosError<T> {
  return axios.isAxiosError(error)
}

/**
 * Check if error is HTTP 401 Unauthorized (session expired / unauthenticated).
 */
export function isUnauthorizedError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 401
}

/**
 * Check if error is HTTP 403 Forbidden (e.g. deactivated account).
 */
export function isForbiddenError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 403
}

/**
 * Check if error is HTTP 404 Not Found (e.g. comic or chapter not found / unapproved).
 */
export function isNotFoundError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 404
}

/**
 * Check if error is HTTP 422 Unprocessable Content (validation failure).
 */
export function isValidationError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 422
}

/**
 * Check if error is HTTP 429 Too Many Requests (rate limit exceeded).
 */
export function isRateLimitError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 429
}

/**
 * Check if error is HTTP 402 Payment Required (insufficient Coins for paid AI feature).
 */
export function isInsufficientCoinsError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 402
}

/**
 * Check if error is HTTP 503 Service Unavailable (AI provider circuit open / temporary outage).
 */
export function isServiceUnavailableError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 503
}

/**
 * Check if request was explicitly cancelled via AbortController.
 */
export function isRequestCancelledError(error: unknown): boolean {
  if (axios.isCancel(error)) {
    return true
  }
  if (isAxiosError(error) && error.code === 'ERR_CANCELED') {
    return true
  }
  return error instanceof Error && (error.name === 'CanceledError' || error.name === 'AbortError')
}

/**
 * Check if request failed due to HTTP timeout.
 */
export function isTimeoutError(error: unknown): boolean {
  return isAxiosError(error) && (error.code === 'ECONNABORTED' || error.response?.status === 504)
}

/**
 * Generate a safe client correlation ID matching backend AiUsageTracker regex.
 */
export function createClientRequestId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `req-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`
}

/**
 * Resolve friendly Vietnamese UX message for AI HTTP statuses (402, 429, 503, timeout, network).
 */
export function resolveAiHttpErrorMessage(
  error: unknown,
  fallback = 'Không thể hoàn thành yêu cầu AI. Vui lòng thử lại sau.'
): string {
  if (isInsufficientCoinsError(error)) {
    return getErrorMessage(
      error,
      'Số dư Coin không đủ để tiếp tục sử dụng tính năng AI. Vui lòng nạp thêm Coin.'
    )
  }
  if (isRateLimitError(error)) {
    const retryAfter = getRetryAfterSeconds(error)
    return retryAfter !== null
      ? `Bạn đã gửi quá nhiều yêu cầu. Vui lòng thử lại sau ${retryAfter} giây.`
      : 'Bạn đã gửi quá nhiều yêu cầu. Vui lòng thử lại sau ít phút.'
  }
  if (isServiceUnavailableError(error)) {
    return 'Dịch vụ AI tạm thời gián đoạn hoặc quá tải. Vui lòng thử lại sau hoặc chuyển sang tìm kiếm thường.'
  }
  if (isTimeoutError(error)) {
    return 'Yêu cầu AI vượt quá thời gian chờ. Vui lòng thử lại hoặc dùng tìm kiếm từ khóa.'
  }
  return getErrorMessage(error, fallback)
}

/**
 * Check if error is HTTP 400 Bad Request (e.g. guest.api blocking already logged-in user).
 */
export function isBadRequestError(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 400
}

/**
 * Extract human-readable error message from unknown error.
 */
const STATUS_MESSAGES: Record<number, string> = {
  401: 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.',
  403: 'Bạn không có quyền thực hiện thao tác này.',
  404: 'Không tìm thấy nội dung yêu cầu.',
  413: 'Tệp tải lên quá lớn.',
  419: 'Phiên làm việc đã hết hạn. Vui lòng tải lại trang.',
  429: 'Bạn thao tác quá nhanh. Vui lòng đợi một chút rồi thử lại.',
}

export function getErrorMessage(error: unknown, fallback = 'Đã có lỗi xảy ra. Vui lòng thử lại.'): string {
  if (isAxiosError<{ message?: string; status?: string }>(error)) {
    // Framework and network errors arrive in English; only messages written in Vietnamese are shown.
    const message = error.response?.data?.message
    if (message && /[À-ỹ]/.test(message)) return message
    return STATUS_MESSAGES[error.response?.status ?? 0] ?? fallback
  }
  if (error instanceof Error) {
    return error.message
  }
  return fallback
}

/**
 * Extract field-specific validation errors from an HTTP 422 error.
 */
export function getValidationErrors(error: unknown): Record<string, string[]> {
  if (isAxiosError<ApiValidationErrorResponse>(error) && error.response?.status === 422) {
    return error.response.data?.errors || {}
  }
  return {}
}

/**
 * Extract Retry-After header in seconds from an HTTP 429 error.
 */
export function getRetryAfterSeconds(error: unknown): number | null {
  if (isAxiosError(error) && error.response?.status === 429) {
    const retryHeader = error.response.headers?.['retry-after']
    if (retryHeader) {
      const parsed = parseInt(String(retryHeader), 10)
      if (!isNaN(parsed)) {
        return parsed
      }
    }
  }
  return null
}

/**
 * Extract X-Request-Id header from an AxiosResponse or AxiosError without generating a replacement ID.
 */
export function getResponseRequestId(source: unknown): string | null {
  let headers: Record<string, unknown> | undefined
  if (isAxiosError(source)) {
    headers = source.response?.headers as Record<string, unknown> | undefined
  } else if (source && typeof source === 'object' && 'headers' in source) {
    headers = (source as { headers?: Record<string, unknown> }).headers
  }
  if (!headers) {
    return null
  }
  const raw = headers['x-request-id'] ?? headers['X-Request-Id']
  if (typeof raw !== 'string') {
    return null
  }
  const trimmed = raw.trim()
  return /^[a-zA-Z0-9._:-]{8,64}$/.test(trimmed) ? trimmed : null
}
