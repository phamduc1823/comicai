<script setup lang="ts">
import { useRoute } from 'vue-router'
import AiComicChatTab from './AiComicChatTab.vue'
import SystemAssistantTab from './SystemAssistantTab.vue'
import { useAuthStore } from '@/stores/auth'
import { useChatbotStore } from '@/stores/chatbot'

const auth = useAuthStore()
const store = useChatbotStore()
const route = useRoute()
const tabs = [
  { key: 'system', label: 'Trợ lý BlueToon' },
  { key: 'ai', label: 'Chat với AI' },
] as const
</script>

<template>
  <section id="chatbot-window" class="chatbot-window" role="dialog" aria-label="Trợ lý BlueToon">
    <header>
      <strong>Trợ lý BlueToon</strong>
      <button type="button" class="minimize" aria-label="Thu nhỏ chatbot" @click="store.isOpen = false">—</button>
    </header>

    <div v-if="!auth.isAuthenticated" class="login-required">
      <p>Vui lòng đăng nhập để sử dụng chatbot.</p>
      <RouterLink :to="{ path: '/login', query: { redirect: route.fullPath } }" class="login-link">Đăng nhập</RouterLink>
    </div>

    <template v-else>
      <div class="tabs" role="tablist">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          role="tab"
          :aria-selected="store.activeTab === tab.key"
          @click="store.activeTab = tab.key"
        >
          {{ tab.label }}
        </button>
      </div>
      <SystemAssistantTab v-if="store.activeTab === 'system'" />
      <AiComicChatTab v-else />
    </template>
  </section>
</template>

<style scoped>
.chatbot-window {
  display: flex;
  flex-direction: column;
  width: 380px;
  height: min(600px, calc(100vh - 180px));
  min-height: 320px;
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-xl);
  background: var(--color-bg-surface);
  box-shadow: var(--shadow-lg);
  overflow: hidden;
}
header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: var(--spacing-xs) var(--spacing-sm);
  border-bottom: 1px solid var(--color-border);
  color: var(--color-text-primary);
}
.minimize {
  border: 0;
  background: none;
  color: var(--color-text-secondary);
  cursor: pointer;
  padding: var(--spacing-2xs) var(--spacing-xs);
}
.tabs {
  display: flex;
  border-bottom: 1px solid var(--color-border);
}
.tabs button {
  flex: 1;
  padding: var(--spacing-xs);
  border: 0;
  border-bottom: 2px solid transparent;
  background: none;
  color: var(--color-text-secondary);
  font: inherit;
  font-size: var(--font-size-sm);
  cursor: pointer;
}
.tabs button[aria-selected='true'] {
  border-bottom-color: var(--color-primary);
  color: var(--color-primary);
  font-weight: var(--font-weight-semibold);
}
.login-required {
  margin: auto;
  padding: var(--spacing-lg);
  text-align: center;
  color: var(--color-text-secondary);
}
.login-link {
  display: inline-block;
  padding: var(--spacing-xs) var(--spacing-lg);
  border-radius: var(--radius-md);
  background: var(--color-primary);
  color: var(--color-text-inverse);
  font-weight: var(--font-weight-semibold);
  text-decoration: none;
}
@media (max-width: 640px) {
  .chatbot-window {
    width: calc(100vw - 16px);
    height: calc(100dvh - 140px);
  }
}
</style>
