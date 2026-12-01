import { watch, onUnmounted, type Ref } from 'vue'
import {
  subscribeCreatorWithdrawalEvents,
  unsubscribeCreatorWithdrawalEvents,
  subscribeAdminWithdrawalEvents,
  unsubscribeAdminWithdrawalEvents,
  onEchoReconnect,
  type WithdrawalEventHandler,
} from '@/services/echoService'
import type { User } from '@/types/auth'

export interface UseWithdrawalRealtimeOptions {
  onCreatorEvent?: WithdrawalEventHandler
  onAdminEvent?: WithdrawalEventHandler
  onReconnect?: () => void
}

/**
 * Composable preparing realtime Echo channel lifecycle for Creator & Admin Withdrawals (P5.1).
 * - Guarantees zero duplicate listeners across remounts
 * - Strictly unsubscribes old user / unauthorized admin channels when user logs out,
 *   switches accounts, is deactivated, or has role changed
 * - Automatically re-syncs via onReconnect callback
 */
export function useWithdrawalRealtime(
  userRef: Ref<User | null>,
  options: UseWithdrawalRealtimeOptions = {}
) {
  let activeCreatorUserId: number | null = null
  let isAdminSubscribed = false
  let boundCreatorHandler: WithdrawalEventHandler | null = null
  let boundAdminHandler: WithdrawalEventHandler | null = null
  let unsubscribeReconnect: (() => void) | null = null

  function teardownCreator(): void {
    if (activeCreatorUserId !== null) {
      if (boundCreatorHandler) {
        unsubscribeCreatorWithdrawalEvents(activeCreatorUserId, boundCreatorHandler)
        boundCreatorHandler = null
      } else {
        unsubscribeCreatorWithdrawalEvents(activeCreatorUserId)
      }
      activeCreatorUserId = null
    }
  }

  function teardownAdmin(): void {
    if (isAdminSubscribed) {
      if (boundAdminHandler) {
        unsubscribeAdminWithdrawalEvents(boundAdminHandler)
        boundAdminHandler = null
      } else {
        unsubscribeAdminWithdrawalEvents()
      }
      isAdminSubscribed = false
    }
  }

  function teardownAll(): void {
    teardownCreator()
    teardownAdmin()
  }

  function syncSubscriptions(user: User | null | undefined): void {
    if (!user || !user.is_active) {
      teardownAll()
      return
    }

    const canAccessCreatorChannel = user.role === 'creator' || user.role === 'admin'
    const canAccessAdminChannel = user.role === 'admin'

    // If user switched IDs or lost creator access, immediately unsubscribe previous user channel
    if (activeCreatorUserId !== null && (activeCreatorUserId !== user.id || !canAccessCreatorChannel)) {
      teardownCreator()
    }

    // If user lost admin privilege, immediately unsubscribe admin withdrawal channel
    if (isAdminSubscribed && !canAccessAdminChannel) {
      teardownAdmin()
    }

    if (canAccessCreatorChannel && activeCreatorUserId !== user.id) {
      activeCreatorUserId = user.id
      boundCreatorHandler = (eventName, payload) => {
        options.onCreatorEvent?.(eventName, payload)
      }
      subscribeCreatorWithdrawalEvents(user.id, boundCreatorHandler)
    }

    if (canAccessAdminChannel && !isAdminSubscribed) {
      isAdminSubscribed = true
      boundAdminHandler = (eventName, payload) => {
        options.onAdminEvent?.(eventName, payload)
      }
      subscribeAdminWithdrawalEvents(boundAdminHandler)
    }
  }

  unsubscribeReconnect = onEchoReconnect(() => {
    if (activeCreatorUserId !== null || isAdminSubscribed) {
      options.onReconnect?.()
    }
  })

  watch(
    () => [userRef.value?.id ?? null, userRef.value?.role ?? null, userRef.value?.is_active ?? false] as const,
    () => {
      syncSubscriptions(userRef.value)
    },
    { immediate: true }
  )

  onUnmounted(() => {
    teardownAll()
    if (unsubscribeReconnect) {
      unsubscribeReconnect()
      unsubscribeReconnect = null
    }
  })

  return {
    syncSubscriptions,
    teardownAll,
  }
}
