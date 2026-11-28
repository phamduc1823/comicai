import { httpClient, isAxiosError } from './httpClient'

export interface ErrorFeedbackPayload {
  error_code: string
  url: string
  description: string
  error_reference?: string | null
}

export interface ErrorFeedbackResponse {
  status: string
  message: string
  data?: {
    id: number
    created_at?: string
  }
}

/**
 * Helper to safely extract error reference code from API error responses.
 */
export function extractErrorReference(error: unknown): string | null {
  if (!isAxiosError(error) || !error.response) return null

  // Check response headers (axios header keys are lowercased)
  const headerRef = error.response.headers?.['x-error-reference']
  if (typeof headerRef === 'string' && headerRef) {
    return headerRef
  }

  // Check response body
  const bodyData = error.response.data as Record<string, unknown> | undefined
  if (bodyData && typeof bodyData.error_reference === 'string' && bodyData.error_reference) {
    return bodyData.error_reference
  }

  return null
}

export class FeedbackService {
  /**
   * Submit an error feedback report to the backend.
   * Publicly accessible by both guests and authenticated users.
   */
  static async sendErrorFeedback(payload: ErrorFeedbackPayload): Promise<ErrorFeedbackResponse> {
    const response = await httpClient.post<ErrorFeedbackResponse>('/error-feedback', {
      error_code: payload.error_code,
      url: payload.url,
      description: payload.description.trim(),
      error_reference: payload.error_reference?.trim() || null,
    })
    return response.data
  }
}
