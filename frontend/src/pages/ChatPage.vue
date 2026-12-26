<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted, toRef, watch } from 'vue'
import { useRoute, useRouter, onBeforeRouteLeave } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useChatStore } from '@/stores/chat'
import { ChatService } from '@/services/chatService'
import { useChatEcho } from '@/composables/useChatEcho'
import ConversationSidebar from '@/components/chat/ConversationSidebar.vue'
import MessageList from '@/components/chat/MessageList.vue'
import MessageComposer from '@/components/chat/MessageComposer.vue'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const chatStore = useChatStore()

const isOpeningFromRoute = ref(false)

// Mục "Hỗ trợ hệ thống" luôn ghim đầu hộp thư
const support = ref<Awaited<ReturnType<typeof ChatService.getSupport>>>(null)

async function loadSupport() {
  try {
    support.value = await ChatService.getSupport()
  } catch {
    // Không tải được thì chỉ ẩn mục ghim, các cuộc trò chuyện khác vẫn dùng bình thường.
  }
}

async function handleSelectSupport(conversationId: number | null) {
  if (conversationId) {
    await handleSelectConversation(conversationId)
  } else if (support.value) {
    chatStore.openDraftConversation(support.value.recipient)
  }
}

// Mobile view state: show message pane when conversation is active
const isMobileActive = computed(() => chatStore.activeConversation !== null)

// Initialize useChatEcho composable with reactive refs for user and active conversation
useChatEcho({
  userRef: toRef(authStore, 'user'),
  conversationIdRef: computed(() => (chatStore.activeConversation ? Number(chatStore.activeConversation.id) : null)),
})

function handleVisibilityChange() {
  const visible = typeof document !== 'undefined' ? document.visibilityState === 'visible' : true
  chatStore.setWindowVisible(visible)
  if (visible && chatStore.activeConversation && authStore.user?.id) {
    // If returning to tab and actively viewing a conversation, mark latest message as read if unread
    if (chatStore.activeMessages.length > 0) {
      const latestMsg = chatStore.activeMessages[chatStore.activeMessages.length - 1]
      if (latestMsg && Number(latestMsg.sender_id) !== Number(authStore.user.id)) {
        chatStore.markAsRead(Number(latestMsg.id), authStore.user.id)
      }
    }
  }
}

onMounted(async () => {
  chatStore.setChatViewActive(true)
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', handleVisibilityChange)
  }

  // Fetch initial conversations list & unread count
  // Tải mục hỗ trợ trước vì máy chủ mở lại cuộc trò chuyện này, sau đó mới đếm tin nhắn chờ
  await loadSupport()
  const initialTab = route.query.tab === 'requests' ? 'requests' : 'main'
  await Promise.all([
    chatStore.fetchConversations(1, 20, initialTab),
    chatStore.fetchUnreadCount(),
    chatStore.fetchMessageRequestsCount(),
  ])

  // Handle query params if navigated with ?user_id=... or ?conversation_id=...
  await handleRouteParams()
})

onBeforeRouteLeave(() => {
  chatStore.setChatViewActive(false)
  chatStore.closeConversation()
})

onUnmounted(() => {
  chatStore.setChatViewActive(false)
  chatStore.closeConversation()
  if (typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', handleVisibilityChange)
  }
})

// Watch query params in case user navigates to /chat with different query
watch(
  () => route.query,
  async () => {
    await handleRouteParams()
  }
)

async function handleRouteParams() {
  const userIdQuery = route.query.user_id
  const convIdQuery = route.query.conversation_id

  if (userIdQuery) {
    const targetUserId = parseInt(String(userIdQuery), 10)
    if (!isNaN(targetUserId) && targetUserId !== authStore.user?.id) {
      isOpeningFromRoute.value = true
      try {
        const res = await ChatService.findDirectConversation(targetUserId)
        if (res.data) {
          // Conversation already exists and has messages, open it directly
          await chatStore.openConversation(res.data.id, authStore.user?.id)
          const currentQuery = { ...route.query }
          delete currentQuery.user_id
          currentQuery.conversation_id = String(res.data.id)
          router.replace({ path: '/chat', query: currentQuery })
        } else if (res.recipient) {
          // No conversation exists yet: open draft conversation state without DB record
          chatStore.openDraftConversation(res.recipient)
        }
      } catch {
        chatStore.error = 'Không thể tìm thấy thông tin người dùng.'
      } finally {
        isOpeningFromRoute.value = false
      }
      return
    }
  }

  if (convIdQuery) {
    const targetConvId = parseInt(String(convIdQuery), 10)
    if (!isNaN(targetConvId) && targetConvId !== chatStore.activeConversation?.id) {
      try {
        await chatStore.openConversation(targetConvId, authStore.user?.id)
      } catch (err: any) {
        const status = err?.response?.status
        if (status === 404 || status === 403) {
          const currentQuery = { ...route.query }
          delete currentQuery.conversation_id
          await router.replace({ path: '/chat', query: currentQuery })
        }
      }
    }
  }
}

async function handleSelectConversation(conversationId: number) {
  if (chatStore.activeConversation?.id === conversationId) return
  try {
    await chatStore.openConversation(conversationId, authStore.user?.id)
    const currentQuery = { ...route.query, conversation_id: String(conversationId) }
    router.replace({ path: '/chat', query: currentQuery })
  } catch (err: any) {
    const status = err?.response?.status
    if (status === 404 || status === 403) {
      const currentQuery = { ...route.query }
      delete currentQuery.conversation_id
      await router.replace({ path: '/chat', query: currentQuery })
    }
  }
}

function handleBackToSidebar() {
  chatStore.closeConversation()
  const currentQuery = { ...route.query }
  delete currentQuery.conversation_id
  router.replace({ path: '/chat', query: currentQuery })
}

async function handleSendMessage(payload: any) {
  try {
    const wasDraft = chatStore.activeConversation?.id === 0
    if (typeof payload === 'string') {
      await chatStore.sendMessage(payload)
    } else {
      await chatStore.sendMessage(
        payload.body || '',
        'text',
        undefined,
        {
          images: payload.images,
          comic_id: payload.comic_id,
          comic_preview: payload.comic_preview,
        }
      )
    }
    if (wasDraft && chatStore.activeConversation?.id) {
      const currentQuery = { ...route.query, conversation_id: String(chatStore.activeConversation.id) }
      router.replace({ path: '/chat', query: currentQuery })
    }
  } catch {
    // The failed message stays in the list, marked as failed
  }
}

function handleToggleMute() {
  const conversation = chatStore.activeConversation
  if (conversation?.id) {
    chatStore.setConversationMuted(conversation.id, !conversation.is_muted)
  }
}

function handleLoadOlderMessages() {
  chatStore.loadOlderMessages()
}

function handleRetrySidebar() {
  chatStore.fetchConversations()
}

async function handleChangeTab(tab: 'main' | 'requests') {
  await Promise.all([chatStore.fetchConversations(1, 20, tab), loadSupport()])
  const query = { ...route.query }
  if (tab === 'requests') {
    query.tab = 'requests'
  } else {
    delete query.tab
  }
  router.replace({ path: '/chat', query })
}

async function handleAcceptRequest() {
  await chatStore.acceptActiveConversation()
}

async function handleRejectRequest() {
  await chatStore.rejectActiveConversation()
  router.replace({ path: '/chat', query: route.query.tab ? { tab: route.query.tab } : {} })
}
</script>

<template>
  <div class="chat-page-container">
    <div class="chat-card" :class="{ 'mobile-viewing-message': isMobileActive }">
      <!-- Left: Conversation Sidebar -->
      <div class="sidebar-wrapper">
        <ConversationSidebar
          :conversations="chatStore.conversations"
          :active-conversation-id="chatStore.activeConversationId"
          :is-loading="chatStore.isLoadingConversations || isOpeningFromRoute"
          :error="chatStore.error"
          :active-tab="chatStore.activeTab"
          :requests-count="chatStore.messageRequestsCount"
          :support="support"
          :active-recipient-id="chatStore.activeConversation?.recipient?.id ?? null"
          @select="handleSelectConversation"
          @select-support="handleSelectSupport"
          @retry="handleRetrySidebar"
          @change-tab="handleChangeTab"
        />
      </div>

      <!-- Right: Message Area (List + Composer) -->
      <main class="chat-main" aria-label="Khu vực tin nhắn">
        <MessageList
          :conversation="chatStore.activeConversation"
          :messages="chatStore.activeMessages"
          :current-user-id="authStore.user?.id"
          :is-recipient-online="chatStore.isUserOnline(chatStore.activeConversation?.recipient?.id)"
          :is-loading="chatStore.isLoadingMessages"
          :has-more="chatStore.messagesPagination.has_more"
          @load-older="handleLoadOlderMessages"
          :is-updating-mute="chatStore.isUpdatingMute"
          @back="handleBackToSidebar"
          @toggle-mute="handleToggleMute"
        >
          <template #below-header>
            <section
              v-if="chatStore.activeConversation?.is_pending_request"
              class="message-request-banner"
              aria-labelledby="message-request-title"
            >
              <div class="banner-desc">
                <h3 id="message-request-title">Tin nhắn chờ</h3>
                <p>
                  <strong>{{ chatStore.activeConversation.recipient?.name || 'Người này' }}</strong> muốn nhắn tin cho
                  bạn. Bạn có chấp nhận không?
                </p>
              </div>
              <div class="banner-actions">
                <button type="button" class="btn-request-accept" @click="handleAcceptRequest">Chấp nhận</button>
                <button type="button" class="btn-request-reject" @click="handleRejectRequest">Từ chối</button>
              </div>
            </section>
          </template>
        </MessageList>

        <MessageComposer
          v-if="chatStore.activeConversation"
          :is-sending="chatStore.isSendingMessage"
          :error="chatStore.error"
          @send="handleSendMessage"
        />
      </main>
    </div>
  </div>
</template>

<style scoped>
.chat-page-container {
  display: flex;
  justify-content: center;
  align-items: center;
  height: calc(100vh - 64px);
  padding: var(--spacing-sm);
  background-color: var(--color-bg);
}

.chat-card {
  display: flex;
  width: 100%;
  max-width: 1200px;
  height: 100%;
  background-color: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  overflow: hidden;
  box-shadow: var(--shadow-lg);
}

.sidebar-wrapper {
  display: flex;
  height: 100%;
}

.chat-main {
  display: flex;
  flex-direction: column;
  flex: 1;
  height: 100%;
  min-width: 0;
  background-color: var(--color-bg);
}

.message-request-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px 16px;
  flex-shrink: 0;
  padding: 14px var(--spacing-md);
  background-color: var(--color-bg-surface);
  border-bottom: 1px solid var(--color-border);
}

.banner-desc {
  flex: 1 1 240px;
}

.banner-desc h3 {
  margin: 0 0 4px;
  font-size: 15px;
  color: #fbbf24;
}

.banner-desc p {
  margin: 0;
  font-size: 14px;
  line-height: 1.5;
  color: var(--color-text-secondary);
  overflow-wrap: anywhere;
}

.banner-actions {
  display: flex;
  gap: 8px;
  flex-shrink: 0;
}

.banner-actions button {
  padding: 8px 16px;
  border: 1px solid var(--color-primary);
  border-radius: var(--radius-md);
  font: inherit;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition: opacity var(--transition-fast), border-color var(--transition-fast);
}

.btn-request-accept {
  background-color: var(--color-primary);
  color: var(--color-text-inverse);
}

.btn-request-accept:hover {
  opacity: 0.88;
}

.banner-actions .btn-request-reject {
  background-color: transparent;
  border-color: var(--color-border);
  color: var(--color-text-secondary);
}

.banner-actions .btn-request-reject:hover {
  border-color: #f87171;
  color: #f87171;
}

@media (max-width: 768px) {
  .chat-page-container {
    padding: 0;
    height: calc(100vh - 64px);
  }

  .chat-card {
    border-radius: 0;
    border: none;
  }

  /* On mobile: toggle between sidebar and message pane */
  .sidebar-wrapper {
    width: 100%;
  }

  .chat-main {
    display: none;
  }

  .chat-card.mobile-viewing-message .sidebar-wrapper {
    display: none;
  }

  .chat-card.mobile-viewing-message .chat-main {
    display: flex;
  }
}
</style>
