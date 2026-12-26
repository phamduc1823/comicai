<script setup lang="ts">
import { computed, onMounted } from 'vue'
import ChatInput from './ChatInput.vue'
import ChatMessageList from './ChatMessageList.vue'
import { useChatbotStore } from '@/stores/chatbot'

const store = useChatbotStore()
const status = computed(() => store.status)
const cannotAfford = computed(
  () => !!status.value && status.value.free_remaining === 0 && status.value.balance < status.value.price
)

onMounted(() => store.loadChat())
</script>

<template>
  <div class="ai-tab">
    <div v-if="status" class="quota">
      <span>Lượt miễn phí: <strong>{{ status.free_remaining }}/{{ status.free_limit }}</strong></span>
      <span>Lượt tiếp theo: <strong>{{ status.free_remaining > 0 ? 'Miễn phí' : `${status.price} Coin` }}</strong></span>
      <span>Số dư: <strong>{{ status.balance.toLocaleString('vi-VN') }} Coin</strong></span>
    </div>

    <ChatMessageList :messages="store.messages" :loading="store.isSending">
      <template #before>
        <p v-if="store.isLoading" class="hint">Đang tải cuộc trò chuyện…</p>
        <p v-else-if="!store.messages.length" class="hint">
          Hỏi về nội dung, so sánh hoặc nhờ gợi ý truyện trên BlueToon. Mỗi ngày 1 tin nhắn miễn phí, sau đó
          {{ status?.price ?? 2 }} Coin mỗi câu trả lời. Lịch sử chỉ được lưu trong ngày.
        </p>
      </template>
    </ChatMessageList>

    <p v-if="status && !status.ai_available" class="banner warning">
      Chat với AI hiện chưa được bật. Bạn vẫn dùng được Trợ lý BlueToon.
    </p>
    <p v-if="store.chatError && !store.needsTopUp" class="banner error" role="alert">
      {{ store.chatError }}
      <button v-if="!status" type="button" @click="store.loadChat()">Thử lại</button>
    </p>
    <p v-if="cannotAfford || store.needsTopUp" class="banner warning">
      Bạn không đủ Coin để gửi thêm tin nhắn.
      <RouterLink to="/wallet">Nạp Coin</RouterLink>
    </p>

    <ChatInput
      v-model="store.draft"
      :max-length="status?.max_message_length ?? 500"
      :disabled="store.isSending || store.isLoading || !status?.ai_available"
      @send="store.send()"
    />
    <button v-if="store.messages.length" type="button" class="clear" :disabled="store.isSending" @click="store.clearChat()">
      Xoá cuộc trò chuyện hôm nay
    </button>
  </div>
</template>

<style scoped>
.ai-tab {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
.quota {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-2xs) var(--spacing-sm);
  padding: var(--spacing-2xs) var(--spacing-sm);
  border-bottom: 1px solid var(--color-border);
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs);
}
.quota strong {
  color: var(--color-text-primary);
}
.hint {
  margin: 0;
  color: var(--color-text-secondary);
  font-size: var(--font-size-sm);
}
.banner {
  margin: 0 var(--spacing-sm);
  padding: var(--spacing-2xs) var(--spacing-xs);
  border-radius: var(--radius-sm);
  font-size: var(--font-size-sm);
}
.banner + .banner {
  margin-top: var(--spacing-2xs);
}
.warning {
  background: var(--color-warning-soft);
  color: var(--color-warning);
}
.error {
  background: var(--color-danger-soft);
  color: var(--color-danger);
}
.banner a {
  color: inherit;
  font-weight: var(--font-weight-bold);
}
.clear {
  align-self: center;
  margin-bottom: var(--spacing-xs);
  border: 0;
  background: none;
  color: var(--color-text-muted);
  font-size: var(--font-size-xs);
  cursor: pointer;
}
</style>
