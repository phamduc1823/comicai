<script setup lang="ts">
import { onMounted, ref, useTemplateRef } from 'vue'
import PolicyContent from '@/components/legal/PolicyContent.vue'
import { CREATOR_POLICY_SECTIONS, CREATOR_POLICY_TITLE } from '@/content/creatorPolicy'

defineEmits<{ accepted: [] }>()

const box = useTemplateRef<HTMLElement>('box')
const hasReachedEnd = ref(false)

function checkEnd() {
  const el = box.value
  if (el && el.scrollTop + el.clientHeight >= el.scrollHeight - 24) hasReachedEnd.value = true
}

onMounted(checkEnd)
</script>

<template>
  <section aria-labelledby="policy-gate-title">
    <h3 id="policy-gate-title">Bước 1: Đọc {{ CREATOR_POLICY_TITLE.toLowerCase() }}</h3>
    <p class="lead">Bạn cần đọc hết quy định dưới đây thì mới mở được biểu mẫu đăng ký.</p>

    <div ref="box" class="box" tabindex="0" role="region" aria-label="Nội dung quy định" @scroll.passive="checkEnd">
      <PolicyContent :sections="CREATOR_POLICY_SECTIONS" />
    </div>

    <button type="button" :disabled="!hasReachedEnd" @click="$emit('accepted')">
      {{ hasReachedEnd ? 'Tôi đã đọc, tiếp tục đăng ký' : 'Cuộn xuống hết quy định để tiếp tục' }}
    </button>
  </section>
</template>

<style scoped>
h3 {
  margin: 0 0 6px;
  font-size: 18px;
  color: #f0f6fc;
}

.lead {
  margin: 0 0 16px;
  font-size: 14px;
  color: #9da7b3;
}

.box {
  max-height: 440px;
  overflow-y: auto;
  padding: 20px;
  border: 1px solid #30363d;
  border-radius: 8px;
  background: #0d1117;
}

.box:focus-visible {
  outline: 2px solid #58a6ff;
}

button {
  margin-top: 20px;
  padding: 11px 18px;
  border: 0;
  border-radius: 6px;
  background: #238636;
  color: #fff;
  font: inherit;
  font-weight: 600;
  cursor: pointer;
}

button:disabled {
  background: #30363d;
  color: #9da7b3;
  cursor: not-allowed;
}
</style>
