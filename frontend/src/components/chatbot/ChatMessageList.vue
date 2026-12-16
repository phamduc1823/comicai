<script setup lang="ts">
import { nextTick, onMounted, ref, watch } from 'vue'
import type { ChatbotMessage } from '@/types/chatbot'

const props = defineProps<{ messages: ChatbotMessage[]; loading?: boolean }>()
const root = ref<HTMLElement | null>(null)

async function scrollToLatest() {
  await nextTick()
  const el = root.value
  if (!el) return
  // Show the start of the newest message so long rankings are readable from the top.
  const last = el.querySelector<HTMLElement>('[data-message]:last-of-type')
  el.scrollTop = props.loading || !last ? el.scrollHeight : last.offsetTop - el.offsetTop - 8
}

onMounted(scrollToLatest)
watch(() => [props.messages.length, props.loading], scrollToLatest)
</script>

<template>
  <div ref="root" class="chatbot-messages" role="log" aria-live="polite">
    <slot name="before" />
    <div v-for="message in messages" :key="message.id" data-message class="message" :class="message.role">
      <p class="bubble">{{ message.content }}</p>
      <ul v-if="message.comics?.length" class="comic-list">
        <li v-for="comic in message.comics" :key="comic.id">
          <RouterLink :to="`/comics/${comic.slug}`" class="comic-card">
            <img v-if="comic.cover_url" :src="comic.cover_url" alt="" loading="lazy" />
            <span class="comic-info">
              <strong>{{ comic.title }}</strong>
              <small v-if="comic.author_name">{{ comic.author_name }}</small>
              <small v-if="comic.stat" class="stat">{{ comic.stat }}</small>
            </span>
          </RouterLink>
        </li>
      </ul>
      <RouterLink v-if="message.link" :to="message.link.to" class="action-link">{{ message.link.label }} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></RouterLink>
    </div>
    <div v-if="loading" class="message assistant">
      <p class="bubble typing" aria-label="Đang trả lời"><span></span><span></span><span></span></p>
    </div>
  </div>
</template>

<style scoped>
.chatbot-messages {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: var(--spacing-sm);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}
.message {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--spacing-2xs);
}
.message.user {
  align-items: flex-end;
}
.bubble {
  margin: 0;
  max-width: 85%;
  padding: var(--spacing-xs) var(--spacing-sm);
  border-radius: var(--radius-lg);
  background: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: var(--font-size-sm);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.user .bubble {
  background: var(--color-primary-active);
  color: #fff;
}
.comic-list {
  list-style: none;
  margin: 0;
  padding: 0;
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
}
.comic-card {
  display: flex;
  gap: var(--spacing-xs);
  padding: var(--spacing-2xs);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-md);
  background: var(--color-bg-card);
  color: var(--color-text-primary);
  text-decoration: none;
}
.comic-card:hover {
  background: var(--color-bg-card-hover);
}
.comic-card img {
  width: 40px;
  height: 56px;
  object-fit: cover;
  border-radius: var(--radius-xs);
  flex-shrink: 0;
}
.comic-info {
  display: flex;
  flex-direction: column;
  min-width: 0;
  font-size: var(--font-size-sm);
}
.comic-info small {
  color: var(--color-text-secondary);
}
.comic-info .stat {
  color: var(--color-primary);
}
.action-link {
  font-size: var(--font-size-sm);
  color: var(--color-primary);
}
.typing {
  display: flex;
  gap: 4px;
}
.typing span {
  width: 6px;
  height: 6px;
  border-radius: var(--radius-full);
  background: var(--color-text-secondary);
  animation: blink 1s infinite ease-in-out;
}
.typing span:nth-child(2) {
  animation-delay: 0.15s;
}
.typing span:nth-child(3) {
  animation-delay: 0.3s;
}
@keyframes blink {
  50% {
    opacity: 0.25;
  }
}
</style>
