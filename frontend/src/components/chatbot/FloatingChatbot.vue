<script setup lang="ts">
import { computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import ChatbotWindow from './ChatbotWindow.vue'
import { useAuthStore } from '@/stores/auth'
import { useChatbotStore } from '@/stores/chatbot'

const route = useRoute()
const auth = useAuthStore()
const store = useChatbotStore()

// No widget on the admin area or the sign-in forms.
const visible = computed(() => !/^\/(admin|login|register)(\/|$)/.test(route.path))
// The messaging page keeps its own send button in the bottom-right corner.
const raised = computed(() => route.path === '/chat')

// Never carry one account's conversation over to another.
watch(
  () => auth.user?.id,
  () => store.reset()
)
</script>

<template>
  <div v-if="visible" class="floating-chatbot" :class="{ raised }" @keydown.esc="store.isOpen = false">
    <ChatbotWindow v-if="store.isOpen" />
    <button
      type="button"
      class="launcher"
      :aria-expanded="store.isOpen"
      aria-controls="chatbot-window"
      :aria-label="store.isOpen ? 'Đóng chatbot' : 'Mở chatbot ComicAI'"
      @click="store.isOpen = !store.isOpen"
    >
      <span v-if="store.isOpen" aria-hidden="true"><i class="fa-solid fa-xmark" aria-hidden="true"></i></span>
      <svg v-else aria-hidden="true" viewBox="0 0 24 24" width="26" height="26" fill="currentColor">
        <path d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z" />
      </svg>
    </button>
  </div>
</template>

<style scoped>
/* Above page content and headers (<= 100), below modals (>= 1000). */
.floating-chatbot {
  position: fixed;
  right: 20px;
  bottom: 20px;
  z-index: 900;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: var(--spacing-sm);
}
.floating-chatbot.raised {
  bottom: 96px;
}
/* Keep the window header on screen when the whole widget is lifted. */
.floating-chatbot.raised :deep(.chatbot-window) {
  max-height: calc(100dvh - 180px);
  min-height: 0;
}
.launcher {
  display: grid;
  place-items: center;
  width: 56px;
  height: 56px;
  border: 0;
  border-radius: var(--radius-full);
  background: var(--color-primary);
  color: #fff;
  box-shadow: var(--shadow-lg);
  font-size: var(--font-size-lg);
  cursor: pointer;
}
.launcher:hover {
  background: var(--color-primary-hover);
}
@media (max-width: 640px) {
  .floating-chatbot {
    right: 8px;
    bottom: 12px;
  }
}
</style>
