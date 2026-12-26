<script setup lang="ts">
import { ref, computed } from 'vue'
import type { ChatUserSummary, Conversation } from '@/types/chat'
import { isUserOnline } from '@/services/echoService'

const props = withDefaults(
  defineProps<{
    conversations: Conversation[]
    activeConversationId: number | null
    isLoading: boolean
    error: string | null
    activeTab?: 'main' | 'requests'
    requestsCount?: number
    support?: { recipient: ChatUserSummary; conversation: Conversation | null } | null
    activeRecipientId?: number | null
  }>(),
  {
    activeTab: 'main',
    requestsCount: 0,
    support: null,
    activeRecipientId: null,
  }
)

const emit = defineEmits<{
  (e: 'select', conversationId: number): void
  (e: 'select-support', conversationId: number | null): void
  (e: 'retry'): void
  (e: 'change-tab', tab: 'main' | 'requests'): void
}>()

const isOnline = (userId?: number | null) => {
  if (!userId) return false
  return isUserOnline(userId)
}

const failedAvatarIds = ref<Set<number>>(new Set())

function getAvatarUrl(recipient?: { avatar_url?: string | null; avatar_path?: string | null } | null): string {
  const raw = recipient?.avatar_url || recipient?.avatar_path
  if (!raw) return ''
  if (raw.startsWith('http://') || raw.startsWith('https://')) {
    return raw
  }
  const clean = raw.replace(/^\/+/, '')
  if (clean.startsWith('storage/')) {
    return `/${clean}`
  }
  return `/storage/${clean}`
}

function handleAvatarError(convId: number) {
  const next = new Set(failedAvatarIds.value)
  next.add(convId)
  failedAvatarIds.value = next
}

const searchQuery = ref('')

const supportId = computed(() => props.support?.recipient.id ?? null)
// Ưu tiên bản trong danh sách vì được cập nhật tức thì, kể cả số tin chưa đọc.
const supportConversation = computed(
  () => props.conversations.find((c) => supportId.value && c.recipient?.id === supportId.value) ?? props.support?.conversation ?? null
)

const filteredConversations = computed(() => {
  const query = searchQuery.value.trim().toLowerCase()
  const validList = props.conversations
    .filter(
      (conv) => conv.id !== 0 && (!supportId.value || conv.recipient?.id !== supportId.value) && (conv.last_message !== null || conv.last_message_at !== null)
    )
    .slice()
    .sort((a, b) => {
      const timeA = a.last_message_at
        ? new Date(a.last_message_at).getTime()
        : (a.last_message?.created_at ? new Date(a.last_message.created_at).getTime() : 0)
      const timeB = b.last_message_at
        ? new Date(b.last_message_at).getTime()
        : (b.last_message?.created_at ? new Date(b.last_message.created_at).getTime() : 0)
      if (timeA !== timeB) {
        return timeB - timeA
      }
      return Number(b.id) - Number(a.id)
    })

  if (!query) {
    return validList
  }
  return validList.filter((conv) => {
    const recipientName = conv.recipient?.name?.toLowerCase() || ''
    const lastMsgBody = conv.last_message?.body?.toLowerCase() || ''
    return recipientName.includes(query) || lastMsgBody.includes(query)
  })
})

function formatTime(isoString: string | null): string {
  if (!isoString) return ''
  try {
    const date = new Date(isoString)
    const now = new Date()
    const diffMs = now.getTime() - date.getTime()
    const diffMins = Math.floor(diffMs / (1000 * 60))
    const diffHours = Math.floor(diffMs / (1000 * 60 * 60))
    const diffDays = Math.floor(diffMs / (1000 * 60 * 60 * 24))

    if (diffMins < 1) return 'Vừa xong'
    if (diffMins < 60) return `${diffMins}p trước`
    if (diffHours < 24) {
      return date.toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })
    }
    if (diffDays === 1) return 'Hôm qua'
    if (diffDays < 7) return `${diffDays} ngày trước`

    return date.toLocaleDateString('vi-VN', { day: '2-digit', month: '2-digit' })
  } catch {
    return ''
  }
}

function getRecipientInitials(conv: Conversation): string {
  const name = conv.recipient?.name?.trim()
  return name ? name.charAt(0).toUpperCase() : 'U'
}
</script>

<template>
  <aside class="conversation-sidebar" aria-label="Danh sách cuộc trò chuyện">
    <!-- Header with Search -->
    <div class="sidebar-header">
      <div class="sidebar-title-row">
        <h2 class="sidebar-title">Tin nhắn</h2>
      </div>

      <div class="search-box">
        <span class="search-icon" aria-hidden="true"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span>
        <input
          v-model="searchQuery"
          type="search"
          placeholder="Tìm kiếm người dùng hoặc tin nhắn..."
          class="search-input"
          aria-label="Tìm kiếm cuộc trò chuyện"
        />
        <button
          v-if="searchQuery"
          type="button"
          class="search-clear"
          aria-label="Xóa tìm kiếm"
          @click="searchQuery = ''"
        >
          <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
      </div>

      <!-- Tab Switcher: Hộp thư & Tin nhắn chờ -->
      <div class="sidebar-tabs" role="tablist" aria-label="Phân loại hộp thư">
        <button
          type="button"
          role="tab"
          class="sidebar-tab-btn"
          :class="{ active: activeTab === 'main' }"
          :aria-selected="activeTab === 'main'"
          @click="emit('change-tab', 'main')"
        >
          <span>Hộp thư</span>
        </button>

        <button
          type="button"
          role="tab"
          class="sidebar-tab-btn"
          :class="{ active: activeTab === 'requests' }"
          :aria-selected="activeTab === 'requests'"
          @click="emit('change-tab', 'requests')"
        >
          <span>Tin nhắn chờ</span>
          <span
            v-if="requestsCount > 0"
            class="tab-count-badge"
            :aria-label="requestsCount + ' tin nhắn chờ chưa đọc'"
          >
            {{ requestsCount > 99 ? '99+' : requestsCount }}
          </span>
        </button>
      </div>
    </div>

    <!-- Error State -->
    <div v-if="error" class="sidebar-error" role="alert">
      <span class="error-text">{{ error }}</span>
      <button type="button" class="btn-retry" @click="emit('retry')">
        Thử lại
      </button>
    </div>

    <!-- Hỗ trợ hệ thống: luôn ghim trên cùng của Hộp thư -->
    <button
      v-if="support && activeTab === 'main'"
      type="button"
      class="conversation-item support-item"
      :class="{ active: activeRecipientId === supportId }"
      @click="emit('select-support', supportConversation?.id || null)"
    >
      <span class="avatar-container avatar-wrapper support-avatar" aria-hidden="true">
        <i class="fa-solid fa-headset"></i>
      </span>
      <span class="conversation-info">
        <span class="conversation-row-top">
          <span class="recipient-name">{{ support.recipient.name }}</span>
          <i v-if="supportConversation?.is_muted" class="fa-solid fa-bell-slash muted-icon" title="Đã tắt thông báo" aria-label="Đã tắt thông báo"></i>
          <i class="fa-solid fa-thumbtack support-pin" title="Đã ghim" aria-hidden="true"></i>
        </span>
        <span class="conversation-row-bottom">
          <span class="last-message-snippet">{{ supportConversation?.last_message?.body || 'Nhắn tin khi bạn cần giúp đỡ' }}</span>
          <span
            v-if="supportConversation && supportConversation.unread_count > 0"
            class="unread-badge"
            :class="{ muted: supportConversation.is_muted }"
            :aria-label="supportConversation.unread_count + ' tin nhắn chưa đọc'"
          >
            {{ supportConversation.unread_count > 99 ? '99+' : supportConversation.unread_count }}
          </span>
        </span>
      </span>
    </button>

    <!-- Loading Skeleton -->
    <div v-if="isLoading && conversations.length === 0" class="sidebar-skeleton-list" aria-busy="true">
      <div v-for="i in 5" :key="i" class="skeleton-item">
        <div class="skeleton-avatar"></div>
        <div class="skeleton-lines">
          <div class="skeleton-line title"></div>
          <div class="skeleton-line snippet"></div>
        </div>
      </div>
    </div>

    <!-- Empty State -->
    <div v-else-if="filteredConversations.length === 0" class="sidebar-empty">
      <div class="empty-icon" aria-hidden="true"><i :class="activeTab === 'requests' ? 'fa-solid fa-inbox' : 'fa-solid fa-comment'" aria-hidden="true"></i></div>
      <p class="empty-text">
        {{
          searchQuery
            ? 'Không tìm thấy cuộc trò chuyện phù hợp.'
            : (activeTab === 'requests'
                ? 'Không có tin nhắn chờ nào.'
                : 'Chưa có cuộc trò chuyện nào.')
        }}
      </p>
    </div>

    <!-- Conversations List -->
    <ul v-else class="conversations-list" role="list">
      <li
        v-for="conv in filteredConversations"
        :key="conv.id"
        class="conversation-item"
        :class="{ active: conv.id === activeConversationId }"
        role="button"
        tabindex="0"
        :aria-selected="conv.id === activeConversationId"
        @click="emit('select', conv.id)"
        @keydown.enter="emit('select', conv.id)"
        @keydown.space.prevent="emit('select', conv.id)"
      >
        <div class="avatar-container">
          <div class="avatar-wrapper">
            <img
              v-if="getAvatarUrl(conv.recipient) && !failedAvatarIds.has(conv.id)"
              :src="getAvatarUrl(conv.recipient)"
              :alt="conv.recipient?.name || 'Avatar'"
              class="recipient-avatar-img"
              @error="handleAvatarError(conv.id)"
            />
            <div v-else class="recipient-avatar-initial">
              {{ getRecipientInitials(conv) }}
            </div>
          </div>
          <span
            v-if="isOnline(conv.recipient?.id)"
            class="avatar-online-dot"
            title="Đang trực tuyến"
            aria-label="Đang trực tuyến"
          ></span>
        </div>

        <div class="conversation-info">
          <div class="conversation-row-top">
            <span class="recipient-name" :title="conv.recipient?.name || 'Người dùng'">
              {{ conv.recipient?.name || 'Người dùng' }}
            </span>
            <i v-if="conv.is_muted" class="fa-solid fa-bell-slash muted-icon" title="Đã tắt thông báo" aria-label="Đã tắt thông báo"></i>
            <span class="timestamp">{{ formatTime(conv.last_message_at) }}</span>
          </div>

          <div class="conversation-row-bottom">
            <span class="last-message-snippet">
              {{ conv.last_message ? conv.last_message.body : 'Bắt đầu cuộc trò chuyện...' }}
            </span>
            <span
              v-if="conv.unread_count > 0"
              class="unread-badge"
              :class="{ muted: conv.is_muted }"
              :aria-label="conv.unread_count + ' tin nhắn chưa đọc'"
            >
              {{ conv.unread_count > 99 ? '99+' : conv.unread_count }}
            </span>
          </div>
        </div>
      </li>
    </ul>
  </aside>
</template>

<style scoped>
.conversation-sidebar {
  display: flex;
  flex-direction: column;
  width: 320px;
  height: 100%;
  background-color: var(--color-bg-surface);
  border-right: 1px solid var(--color-border);
  flex-shrink: 0;
  overflow: hidden;
}

.sidebar-header {
  padding: var(--spacing-sm) var(--spacing-md) 0 var(--spacing-md);
  border-bottom: 1px solid var(--color-border);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  background-color: var(--color-bg-surface);
}

.sidebar-tabs {
  display: flex;
  gap: 8px;
  background: transparent;
  border: none;
  padding: 0;
  margin-top: 4px;
}

.sidebar-tab-btn {
  flex: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 10px 8px;
  border: none;
  background: transparent;
  color: var(--color-text-secondary);
  font-family: inherit;
  font-size: 0.875rem;
  font-weight: var(--font-weight-medium, 500);
  cursor: pointer;
  position: relative;
  transition: color var(--transition-fast, 0.15s ease);
}

.sidebar-tab-btn::after {
  content: '';
  position: absolute;
  left: 0;
  bottom: 0;
  width: 100%;
  height: 3px;
  background-color: var(--color-primary);
  border-radius: var(--radius-full, 9999px);
  transform: scaleX(0);
  transform-origin: left;
  transition: transform 300ms cubic-bezier(0.4, 0, 0.2, 1);
  pointer-events: none;
}

.sidebar-tab-btn:hover {
  color: var(--color-primary);
  background: transparent;
}

.sidebar-tab-btn:hover::after {
  transform: scaleX(1);
}

.sidebar-tab-btn.active {
  color: var(--color-primary);
  background: transparent;
  font-weight: var(--font-weight-bold, 700);
  box-shadow: none;
}

.sidebar-tab-btn.active::after {
  transform: scaleX(1);
}

.tab-count-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: var(--color-danger, #ef4444);
  color: #ffffff;
  font-size: 0.6875rem;
  font-weight: var(--font-weight-bold, 700);
  padding: 1px 6px;
  border-radius: 9999px;
  line-height: 1.2;
}

.sidebar-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.sidebar-title {
  font-size: var(--font-size-base);
  font-weight: var(--font-weight-bold);
  color: var(--color-text-primary);
  margin: 0;
}

.search-box {
  position: relative;
  display: flex;
  align-items: center;
}

.search-icon {
  position: absolute;
  left: 9px;
  font-size: 13px;
  color: var(--color-text-muted);
  pointer-events: none;
}

.search-input {
  width: 100%;
  padding: 6px 28px 6px 30px;
  font-size: var(--font-size-xs);
  background-color: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  color: var(--color-text-primary);
  outline: none;
  transition: border-color var(--transition-fast);
}

.search-input:focus {
  border-color: var(--color-primary);
}

.search-clear {
  position: absolute;
  right: 7px;
  background: transparent;
  border: none;
  color: var(--color-text-muted);
  font-size: 12px;
  cursor: pointer;
  padding: 2px;
}

.sidebar-error {
  padding: var(--spacing-xs) var(--spacing-sm);
  background-color: var(--color-danger-soft);
  color: var(--color-danger);
  font-size: var(--font-size-xs);
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-bottom: 1px solid var(--color-danger);
}

.btn-retry {
  background: var(--color-danger);
  color: var(--color-text-inverse);
  border: none;
  border-radius: var(--radius-sm);
  padding: 2px 8px;
  font-size: 11px;
  cursor: pointer;
}

.sidebar-skeleton-list {
  padding: var(--spacing-xs);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.skeleton-item {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  padding: var(--spacing-sm);
  border-radius: var(--radius-md);
  background-color: var(--color-bg-elevated);
  opacity: 0.5;
}

.skeleton-avatar {
  width: 40px;
  height: 40px;
  border-radius: 50%;
  background-color: var(--color-border);
  flex-shrink: 0;
}

.skeleton-lines {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.skeleton-line {
  height: 10px;
  background-color: var(--color-border);
  border-radius: var(--radius-sm);
}

.skeleton-line.title {
  width: 60%;
}

.skeleton-line.snippet {
  width: 85%;
}

.sidebar-empty {
  padding: var(--spacing-xl) var(--spacing-md);
  text-align: center;
  color: var(--color-text-muted);
}

.empty-icon {
  font-size: 32px;
  margin-bottom: var(--spacing-xs);
}

.empty-text {
  font-size: var(--font-size-xs);
  margin: 0;
}

.conversations-list {
  list-style: none;
  margin: 0;
  padding: 4px;
  overflow-y: auto;
  flex: 1;
}

.conversation-item {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  padding: var(--spacing-sm);
  border-radius: var(--radius-md);
  cursor: pointer;
  transition: all var(--transition-fast);
  border-bottom: 1px solid rgba(255, 255, 255, 0.03);
}

.conversation-item:hover {
  background-color: var(--color-bg-elevated);
}

.conversation-item.active {
  background-color: var(--color-primary-soft);
  border-color: rgba(56, 189, 248, 0.3);
}

.support-item {
  flex-shrink: 0;
  margin: 4px 4px 0;
  border: 1px solid var(--color-border);
  background-color: var(--color-bg-surface-raised);
  font: inherit;
  text-align: left;
}

.support-item .support-avatar {
  width: 40px;
  height: 40px;
  color: var(--color-primary);
}

.support-pin {
  flex-shrink: 0;
  font-size: 11px;
  color: var(--color-primary);
}

.avatar-container {
  position: relative;
  width: 40px;
  height: 40px;
  flex-shrink: 0;
}

.avatar-wrapper {
  width: 100%;
  height: 100%;
  border-radius: 50%;
  overflow: hidden;
  background-color: var(--color-primary-soft);
  display: flex;
  align-items: center;
  justify-content: center;
}

.avatar-online-dot {
  position: absolute;
  bottom: 0px;
  right: 0px;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background-color: var(--color-success);
  border: 2px solid var(--color-bg-surface);
  box-shadow: 0 0 0 1px rgba(0, 0, 0, 0.2);
  pointer-events: none;
  transition: border-color var(--transition-fast);
}

.conversation-item:hover .avatar-online-dot {
  border-color: var(--color-bg-elevated);
}

.conversation-item.active .avatar-online-dot {
  border-color: #1e293b;
}

.recipient-avatar-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.recipient-avatar-initial {
  color: var(--color-primary);
  font-weight: var(--font-weight-bold);
  font-size: var(--font-size-sm);
}

.conversation-info {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.conversation-row-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.recipient-name {
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  color: var(--color-text-primary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.timestamp {
  font-size: 10px;
  color: var(--color-text-muted);
  flex-shrink: 0;
}

.conversation-row-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.last-message-snippet {
  font-size: 11px;
  color: var(--color-text-secondary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  flex: 1;
}

.conversation-item.active .last-message-snippet {
  color: var(--color-text-primary);
}

.unread-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 18px;
  padding: 0 5px;
  border-radius: var(--radius-full);
  background-color: var(--color-primary);
  color: var(--color-text-inverse);
  font-size: 10px;
  font-weight: var(--font-weight-bold);
  flex-shrink: 0;
}

.unread-badge.muted {
  background-color: var(--color-text-muted);
}

.muted-icon {
  margin: 0 auto 0 6px;
  font-size: 11px;
  color: var(--color-text-muted);
  flex-shrink: 0;
}
</style>
