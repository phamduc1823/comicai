import { watch, onUnmounted, type Ref } from 'vue'
import {
  subscribeUserNotifications,
  unsubscribeUserNotifications,
  onEchoReconnect,
} from '@/services/echoService'
import { useNotificationStore } from '@/stores/notification'
import { useAuthStore } from '@/stores/auth'
import { useWalletStore } from '@/stores/wallet'
import type { User } from '@/types/auth'
import type { NotificationCreatedPayload } from '@/types/notification'

// Periodic polling interval (10 seconds, within the 10-15s required range)
const POLL_INTERVAL_MS = 10_000

// Notifications that mean the wallet balance has just changed on the server
const WALLET_TYPES = [
  'coin_payment_approved',
  'creator_revenue_received',
  'creator_revenue_clawback',
  'wallet_refund',
  'withdrawal_cancelled',
  'withdrawal_rejected',
  'withdrawal_failed',
]

/**
 * Composable managing realtime notification listeners and safe visibility-aware polling.
 * - Reuses existing private user channel `chat.user.{userId}` (.NotificationCreated)
 * - Whitelists likes, comments, and creator application status events
 * - Prevents duplicate listener registration on remount or user switch
 * - Provides gentle 10s visibility-aware polling with concurrency guard
 * - Immediately syncs badge and notification list without full page reload
 * - Automatically cleans up listeners, intervals, and state on logout or unmount
 */
export function useNotificationRealtime(userRef: Ref<User | null>) {
  const notificationStore = useNotificationStore()

  let currentSubscribedUserId: number | null = null
  let unsubscribeReconnect: (() => void) | null = null
  let pollTimer: ReturnType<typeof setInterval> | null = null
  let currentHandler: ((payload: NotificationCreatedPayload) => void) | null = null
  let isPolling = false
  const dispatchedNotificationIds = new Set<string>()

  function stopPolling(): void {
    if (pollTimer !== null) {
      clearInterval(pollTimer)
      pollTimer = null
    }
  }

  function dispatchNotificationReceivedOnce(payload: NotificationCreatedPayload): void {
    const id = payload.notification?.id
    if (id) {
      if (dispatchedNotificationIds.has(id)) return
      dispatchedNotificationIds.add(id)
    }
    if (typeof window !== 'undefined') {
      window.dispatchEvent(new CustomEvent('app:notification-received', { detail: payload }))
    }
  }

  async function executePoll(): Promise<void> {
    if (!currentSubscribedUserId || isPolling) return
    // Pause polling when browser tab is inactive / hidden
    if (typeof document !== 'undefined' && document.hidden) return

    isPolling = true
    try {
      const prevUnread = notificationStore.unreadCount
      const hadLoaded = notificationStore.hasLoadedOnce
      const prevIds = new Set(notificationStore.items.map((item) => item.id))
      await notificationStore.fetchUnreadCount()

      // When unread count changes or list has been opened/loaded, sync page 1
      if (notificationStore.unreadCount !== prevUnread || hadLoaded) {
        await notificationStore.fetchNotifications(1)

        if (hadLoaded) {
          for (const item of notificationStore.items) {
            if (!prevIds.has(item.id)) {
              dispatchNotificationReceivedOnce({
                notification: item,
                unread_count: notificationStore.unreadCount,
              })
            }
          }
        } else if (notificationStore.unreadCount > prevUnread) {
          const delta = Math.max(1, notificationStore.unreadCount - prevUnread)
          const newlyUnread = notificationStore.items.filter((item) => !item.is_read).slice(0, delta)
          for (const item of newlyUnread) {
            dispatchNotificationReceivedOnce({
              notification: item,
              unread_count: notificationStore.unreadCount,
            })
          }
        }
      }
    } catch {
      // Keep previous count silently on background sync failure
    } finally {
      isPolling = false
    }
  }

  function startPolling(): void {
    stopPolling()
    pollTimer = setInterval(executePoll, POLL_INTERVAL_MS)
  }

  function handleVisibilityChange(): void {
    if (typeof document !== 'undefined' && !document.hidden && currentSubscribedUserId) {
      // Immediately sync when tab becomes active again
      executePoll()
    }
  }

  function teardownSubscription(): void {
    if (currentSubscribedUserId !== null) {
      if (currentHandler) {
        unsubscribeUserNotifications(currentSubscribedUserId, currentHandler)
        currentHandler = null
      } else {
        unsubscribeUserNotifications(currentSubscribedUserId)
      }
      currentSubscribedUserId = null
    }
    dispatchedNotificationIds.clear()
    stopPolling()
    if (typeof document !== 'undefined') {
      document.removeEventListener('visibilitychange', handleVisibilityChange)
    }
  }

  function syncSubscription(userId: number | null | undefined): void {
    if (currentSubscribedUserId !== null && currentSubscribedUserId !== userId) {
      teardownSubscription()
      notificationStore.$reset()
    }

    if (userId && currentSubscribedUserId !== userId) {
      currentSubscribedUserId = userId
      notificationStore.fetchUnreadCount()

      currentHandler = (payload: NotificationCreatedPayload) => {
        // Bell icon accepts Likes, Comments, and Creator application approval/rejection
        const type = payload.notification?.type || ''
        const bellTypes = [
          'post_liked',
          'post_commented',
          'comic_commented',
          'chapter_commented',
          'creator_application_approved',
          'creator_application_rejected',
          'creator_application_submitted',
          'comic_submitted_for_review',
          'comic_changes_submitted',
          'comic_review_result',
          'comic_changes_review_result',
          'chapter_submitted_for_review',
          'chapter_batch_review_result',
          'report_submitted',
          'report_processed',
          'error_feedback_submitted',
          'creator_revenue_received',
          'creator_revenue_clawback',
          'wallet_refund',
          'coin_payment_submitted',
          'coin_payment_approved',
          'withdrawal_created',
          'withdrawal_cancelled',
          'withdrawal_processing',
          'withdrawal_rejected',
          'withdrawal_paid',
          'withdrawal_failed',
          'content_violation_warning',
          'account_status_changed',
          'creator_privilege_changed',
          'user_followed',
          'new_chapter_published',
          'system_broadcast',
        ]
        if (bellTypes.includes(type)) {
          notificationStore.handleRealtimeNotification(payload)
          if (type === 'creator_application_approved') {
            useAuthStore().fetchUser()
          }
          if (WALLET_TYPES.includes(type)) {
            useWalletStore().fetchWallet(true)
          }
          dispatchNotificationReceivedOnce(payload)
        }
      }
      subscribeUserNotifications(userId, currentHandler)

      if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', handleVisibilityChange)
      }
      startPolling()
    } else if (!userId) {
      teardownSubscription()
      notificationStore.$reset()
    }
  }

  // Resync unread count and list upon WebSocket reconnect
  unsubscribeReconnect = onEchoReconnect(() => {
    if (currentSubscribedUserId !== null) {
      notificationStore.fetchUnreadCount()
      if (notificationStore.items.length > 0 || notificationStore.hasLoadedOnce) {
        notificationStore.fetchNotifications(1)
      }
    }
  })

  watch(
    () => userRef.value?.id,
    (newUserId) => {
      syncSubscription(newUserId)
    },
    { immediate: true }
  )

  onUnmounted(() => {
    teardownSubscription()
    if (unsubscribeReconnect) {
      unsubscribeReconnect()
      unsubscribeReconnect = null
    }
  })

  return {
    syncSubscription,
    teardownSubscription,
  }
}
