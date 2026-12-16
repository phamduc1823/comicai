<script setup lang="ts">
const props = defineProps<{ modelValue: string; maxLength: number; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [value: string]; send: [] }>()

function onEnter(event: KeyboardEvent) {
  // Do not send while a Vietnamese input method is still composing.
  if (event.shiftKey || event.isComposing) return
  event.preventDefault()
  if (!props.disabled && props.modelValue.trim()) emit('send')
}
</script>

<template>
  <form class="chatbot-input" @submit.prevent="emit('send')">
    <textarea
      :value="modelValue"
      :maxlength="maxLength"
      :disabled="disabled"
      rows="2"
      placeholder="Hỏi về truyện tranh…"
      aria-label="Nội dung tin nhắn"
      @input="emit('update:modelValue', ($event.target as HTMLTextAreaElement).value)"
      @keydown.enter="onEnter"
    ></textarea>
    <button type="submit" :disabled="disabled || !modelValue.trim()">Gửi</button>
  </form>
</template>

<style scoped>
.chatbot-input {
  display: flex;
  gap: var(--spacing-xs);
  padding: var(--spacing-xs) var(--spacing-sm) var(--spacing-sm);
}
textarea {
  flex: 1;
  min-width: 0;
  resize: none;
  padding: var(--spacing-xs);
  border: 1px solid var(--color-border-subtle);
  border-radius: var(--radius-md);
  background: var(--color-bg);
  color: var(--color-text-primary);
  font: inherit;
  font-size: var(--font-size-sm);
}
textarea:focus-visible {
  outline: 2px solid var(--color-primary);
}
button {
  align-self: stretch;
  padding: 0 var(--spacing-md);
  border: 0;
  border-radius: var(--radius-md);
  background: var(--color-primary);
  color: var(--color-text-inverse);
  font-weight: var(--font-weight-semibold);
  cursor: pointer;
}
button:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
