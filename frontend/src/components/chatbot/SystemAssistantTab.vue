<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import ChatMessageList from './ChatMessageList.vue'
import { useChatbotStore } from '@/stores/chatbot'

const store = useChatbotStore()
const activeGroup = ref('discovery')
const items = computed(() => store.menu.find((group) => group.key === activeGroup.value)?.items ?? [])

onMounted(() => store.loadMenu())
</script>

<template>
  <div class="system-tab">
    <ChatMessageList :messages="store.systemMessages" :loading="store.isAsking">
      <template #before>
        <p v-if="!store.systemMessages.length" class="intro">
          Chào bạn! Chọn một câu hỏi bên dưới. Mục này miễn phí.
        </p>
      </template>
    </ChatMessageList>

    <p v-if="store.systemError" class="error" role="alert">
      {{ store.systemError }}
      <button v-if="!store.menu.length" type="button" @click="store.loadMenu()">Thử lại</button>
    </p>

    <div class="suggestions">
      <div class="groups">
        <button
          v-for="group in store.menu"
          :key="group.key"
          type="button"
          :class="{ active: group.key === activeGroup }"
          :aria-pressed="group.key === activeGroup"
          @click="activeGroup = group.key"
        >
          {{ group.label }}
        </button>
      </div>
      <div class="questions">
        <button
          v-for="item in items"
          :key="item.id"
          type="button"
          :disabled="store.isAsking"
          @click="store.ask(item.id, item.label)"
        >
          {{ item.label }}
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.system-tab {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
.intro {
  margin: 0;
  color: var(--color-text-secondary);
  font-size: var(--font-size-sm);
}
.error {
  margin: 0;
  padding: var(--spacing-2xs) var(--spacing-sm);
  color: var(--color-danger);
  font-size: var(--font-size-sm);
}
.suggestions {
  border-top: 1px solid var(--color-border);
  padding: var(--spacing-xs) var(--spacing-sm);
}
.groups {
  display: flex;
  gap: var(--spacing-2xs);
  margin-bottom: var(--spacing-xs);
  flex-wrap: wrap;
}
button {
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-full);
  background: transparent;
  color: var(--color-text-secondary);
  font: inherit;
  font-size: var(--font-size-xs);
  padding: var(--spacing-2xs) var(--spacing-xs);
  cursor: pointer;
}
.groups button.active {
  border-color: var(--color-primary);
  background: var(--color-primary-soft);
  color: var(--color-primary);
}
.questions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-2xs);
  max-height: 112px;
  overflow-y: auto;
}
.questions button {
  color: var(--color-text-primary);
  text-align: left;
}
.questions button:hover:not(:disabled) {
  border-color: var(--color-primary);
}
.questions button:disabled {
  opacity: 0.5;
}
</style>
