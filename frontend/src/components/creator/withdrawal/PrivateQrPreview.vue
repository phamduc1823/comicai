<script setup lang="ts">
import { ref, watch, onUnmounted } from 'vue'
import { CreatorWithdrawalService } from '@/services/creatorWithdrawalService'
import { mapWithdrawalApiError } from '@/utils/withdrawal'

const props = defineProps<{
  qrUrl: string | null
  alt?: string
}>()

const objectUrl = ref<string | null>(null)
const isLoading = ref(false)
const errorMessage = ref<string | null>(null)
let fetchToken = 0

function revokeCurrentUrl() {
  if (objectUrl.value) {
    URL.revokeObjectURL(objectUrl.value)
    objectUrl.value = null
  }
}

async function loadQr(url: string | null) {
  const token = ++fetchToken
  revokeCurrentUrl()
  errorMessage.value = null

  if (!url) {
    isLoading.value = false
    return
  }

  isLoading.value = true
  try {
    const blobUrl = await CreatorWithdrawalService.fetchPrivateQrObjectUrl(url)
    if (token !== fetchToken) {
      URL.revokeObjectURL(blobUrl)
      return
    }
    objectUrl.value = blobUrl
  } catch (err: unknown) {
    if (token !== fetchToken) return
    errorMessage.value = mapWithdrawalApiError(err, 'Không thể tải ảnh QR ngân hàng.')
  } finally {
    if (token === fetchToken) {
      isLoading.value = false
    }
  }
}

watch(
  () => props.qrUrl,
  (url) => {
    loadQr(url)
  },
  { immediate: true }
)

onUnmounted(() => {
  fetchToken++
  revokeCurrentUrl()
})
</script>

<template>
  <div class="private-qr-box">
    <div v-if="isLoading" class="qr-state">
      <span class="qr-spinner" aria-hidden="true"></span>
      <span>Đang tải ảnh QR bảo mật...</span>
    </div>
    <div v-else-if="errorMessage" class="qr-state qr-error" role="alert">
      <span><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ errorMessage }}</span>
      <button type="button" class="qr-retry-btn" @click="loadQr(qrUrl)">Thử lại</button>
    </div>
    <img
      v-else-if="objectUrl"
      :src="objectUrl"
      :alt="alt || 'Ảnh QR nhận tiền ngân hàng'"
      class="qr-image"
    />
    <div v-else class="qr-state qr-empty">Không có ảnh QR đính kèm.</div>
  </div>
</template>

<style scoped>
.private-qr-box {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 180px;
  padding: var(--spacing-md);
  border-radius: var(--radius-md);
  background-color: var(--color-bg-surface);
  border: 1px dashed var(--color-border-subtle);
}

.qr-image {
  max-width: 240px;
  max-height: 240px;
  width: 100%;
  height: auto;
  object-fit: contain;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border);
}

.qr-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--spacing-xs);
  color: var(--color-text-secondary);
  font-size: var(--font-size-sm);
  text-align: center;
}

.qr-error {
  color: var(--color-danger);
}

.qr-retry-btn {
  padding: 6px 12px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border-subtle);
  background-color: var(--color-bg-elevated);
  color: var(--color-text-primary);
  font-size: var(--font-size-xs);
  cursor: pointer;
}

.qr-retry-btn:hover {
  border-color: var(--color-primary);
  color: var(--color-primary);
}

.qr-spinner {
  width: 22px;
  height: 22px;
  border: 2px solid var(--color-border-subtle);
  border-top-color: var(--color-primary);
  border-radius: 50%;
  animation: qr-spin 0.8s linear infinite;
}

@keyframes qr-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
