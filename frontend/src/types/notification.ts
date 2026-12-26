/**
 * Types for Notification System matching Laravel Backend NotificationResource
 * Implemented in CAI-NOTIF-01
 */

export type NotificationKind =
  | 'new_message'
  | 'post_liked'
  | 'post_commented'
  | 'creator_application_approved'
  | 'creator_application_rejected'
  | 'comic_submitted_for_review'
  | 'comic_review_result'
  | 'comic_changes_review_result'
  | 'chapter_batch_review_result'
  | 'report_processed'
  | 'content_violation_warning'
  | 'wallet_refund'
  | 'creator_revenue_clawback'
  | 'account_status_changed'
  | 'creator_privilege_changed'
  | 'user_followed'
  | 'new_chapter_published'
  | 'system_broadcast'
  | 'coin_payment_submitted'
  | 'coin_payment_approved'
  | 'withdrawal_created'
  | 'withdrawal_cancelled'
  | 'withdrawal_processing'
  | 'withdrawal_rejected'
  | 'withdrawal_paid'
  | 'withdrawal_failed'
  | string

export interface NotificationActor {
  id: number | null
  name: string
  avatar_path: string | null
  avatar_url: string | null
  role: string
}

export interface NotificationTarget {
  type:
    | 'conversation'
    | 'post'
    | 'creator_application'
    | 'comic_moderation'
    | 'creator_comic'
    | 'creator_withdrawal'
    | 'admin_withdrawal'
    | string
  id: number | null
  message_id?: number | null
  comment_id?: number | null
  comic_slug?: string | null
  chapter_number?: string | number | null
  withdrawal_code?: string | null
  url: string
}

export interface NotificationItem {
  id: string
  type: NotificationKind
  title: string
  body: string
  actor: NotificationActor | null
  target: NotificationTarget | null
  is_read: boolean
  read_at: string | null
  created_at: string | null
}

export interface NotificationsPaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
  unread_count: number
}

export interface NotificationsListResponse {
  data: NotificationItem[]
  meta: NotificationsPaginationMeta
}

export interface NotificationCreatedPayload {
  notification: NotificationItem
  unread_count: number
}

export type WithdrawalEventName =
  | 'withdrawal.created'
  | 'withdrawal.cancelled'
  | 'withdrawal.processing'
  | 'withdrawal.rejected'
  | 'withdrawal.paid'
  | 'withdrawal.failed'

export interface WithdrawalRealtimePayload {
  withdrawal_id: number
  withdrawal_code: string
  creator_id: number
  amount_vnd: number
  amount_coin: number
  status: string
  created_at: string | null
  occurred_at: string
}
