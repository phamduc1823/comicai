<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { MAX_POST_LENGTH, mergeDraft, usePostAssistant } from '@/composables/usePostAssistant'
import ComicPicker from '@/components/community/ComicPicker.vue'
import { useAuthStore } from '@/stores/auth'
import type { ComicListItem } from '@/types/catalog'

const props = defineProps<{
  modelValue: string
  comics: ComicListItem[]
  comicId?: number | null
  startOpen?: boolean
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void
  (e: 'busy', value: boolean): void
  (e: 'comic-found', comic: ComicListItem): void
  /** The comic chosen here, so the post can attach the same one. */
  (e: 'comic-picked', value: number | null, previous: number | null): void
}>()

const auth = useAuthStore()
const assistant = usePostAssistant()
const {
  status, loadError, error, isGenerating, mode, topic, style, length, draft, ideas, lastCharge,
  canAfford, canGenerate, costLabel, generate, useIdea,
} = assistant
const selectedComic = assistant.comicId

const isOpen = ref(false)
const consented = ref(false)
const askHow = ref(false)
const undo = ref<{ before: string; after: string } | null>(null)
// The draft went straight into the empty composer, so no separate preview is needed.
const autoFilled = ref(false)

const consentKey = computed(() => `ai-post-consent:${auth.user?.id ?? 'me'}`)
const appendTooLong = computed(() => mergeDraft(props.modelValue, draft.value, 'append').length > MAX_POST_LENGTH)
// Undo only while the composer still holds exactly what was applied, so later typing is never lost.
const canUndo = computed(() => undo.value !== null && undo.value.after === props.modelValue)

function toggle() {
  isOpen.value = !isOpen.value
  if (isOpen.value && !status.value) assistant.load()
}

function acceptNotice() {
  consented.value = true
  try {
    localStorage.setItem(consentKey.value, '1')
  } catch {
    // Storage may be blocked: the notice simply shows again next time.
  }
}

async function runGenerate() {
  await generate()
  if (error.value) return
  // Checked after the answer arrives: text typed while waiting is never overwritten.
  autoFilled.value = !!draft.value && !props.modelValue.trim()
  if (autoFilled.value) apply('replace')
}

function requestApply() {
  if (!draft.value.trim()) return
  if (props.modelValue.trim()) askHow.value = true
  else apply('replace')
}

function apply(how: 'replace' | 'append') {
  const after = mergeDraft(props.modelValue, draft.value, how)
  undo.value = { before: props.modelValue, after }
  askHow.value = false
  emit('update:modelValue', after)
}

function restore() {
  if (!canUndo.value || !undo.value) return
  emit('update:modelValue', undo.value.before)
  undo.value = null
  // Keep the draft reachable after undoing.
  autoFilled.value = false
}

watch(isGenerating, (value) => emit('busy', value))
watch(draft, () => (askHow.value = false))
// The comic attached to the post is the default here. Detaching it keeps this choice.
watch(
  () => props.comicId,
  (value) => {
    if (value) selectedComic.value = value
  },
  { immediate: true }
)

function pickComic(value: number | null) {
  const previous = selectedComic.value
  selectedComic.value = value
  emit('comic-picked', value, previous)
}

onMounted(() => {
  try {
    consented.value = localStorage.getItem(consentKey.value) === '1'
  } catch {
    consented.value = false
  }
})

if (props.startOpen) toggle()
</script>

<template>
  <section class="ai-post">
    <button type="button" class="ai-toggle" :aria-expanded="isOpen" @click="toggle">
      <span><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> AI hỗ trợ viết bài</span>
      <span aria-hidden="true"><i :class="isOpen ? 'fa-solid fa-chevron-up' : 'fa-solid fa-chevron-down'" aria-hidden="true"></i></span>
    </button>

    <div v-if="isOpen" class="ai-panel">
      <p v-if="loadError" class="ai-error" role="alert">
        {{ loadError }}
        <button type="button" class="ai-link" @click="assistant.load()">Thử lại</button>
      </p>
      <p v-else-if="!status" class="ai-muted">Đang tải...</p>
      <p v-else-if="!status.ai_available" class="ai-muted">
        Trợ lý viết bài hiện chưa sẵn sàng. Bạn vẫn có thể tự viết và đăng bài như bình thường.
      </p>

      <template v-else>
        <div v-if="!consented" class="ai-notice">
          <p>
            Nội dung bạn nhập và thông tin truyện được chọn sẽ được gửi tới Google Gemini để hỗ trợ tạo nội dung.
            Vui lòng không nhập thông tin cá nhân hoặc dữ liệu nhạy cảm.
          </p>
          <button type="button" class="ai-btn ai-btn-primary ai-consent-btn" data-test="consent" @click="acceptNotice">Tôi đã hiểu</button>
        </div>

        <div class="ai-modes" role="group" aria-label="Chế độ">
          <button type="button" class="ai-chip" :class="{ active: mode === 'write' }" :aria-pressed="mode === 'write'" :disabled="isGenerating" @click="mode = 'write'">Viết bài mới</button>
          <button type="button" class="ai-chip" :class="{ active: mode === 'ideas' }" :aria-pressed="mode === 'ideas'" :disabled="isGenerating" @click="mode = 'ideas'">Gợi ý ý tưởng</button>
        </div>

        <label class="ai-field">
          <span>Chủ đề hoặc ý tưởng <span class="ai-required">*</span></span>
          <textarea v-model="topic" rows="2" :maxlength="status.max_topic_length" :disabled="isGenerating" placeholder="Ví dụ: cảm nhận của mình về một bộ truyện trinh thám"></textarea>
          <small>{{ topic.length }} / {{ status.max_topic_length }}</small>
        </label>

        <div class="ai-grid">
          <div class="ai-field">
            <span>Truyện</span>
            <ComicPicker
              :model-value="selectedComic"
              :comics="comics"
              empty-label="-- Không chọn --"
              :disabled="isGenerating"
              @update:model-value="pickComic"
              @found="emit('comic-found', $event)"
            />
          </div>
          <label class="ai-field">
            <span>Phong cách <span class="ai-required">*</span></span>
            <select v-model="style" :disabled="isGenerating">
              <option v-for="item in status.styles" :key="item.value" :value="item.value">{{ item.label }}</option>
            </select>
          </label>
          <label v-if="mode === 'write'" class="ai-field" data-test="length">
            <span>Độ dài <span class="ai-required">*</span></span>
            <select v-model="length" :disabled="isGenerating">
              <option v-for="item in status.lengths" :key="item.value" :value="item.value">{{ item.label }}</option>
            </select>
          </label>
        </div>

        <p class="ai-cost" data-test="cost">{{ costLabel }}</p>
        <p v-if="!canAfford" class="ai-error">
          Số dư Coin không đủ. <RouterLink to="/wallet" class="ai-link">Nạp thêm Coin</RouterLink>
        </p>

        <button type="button" class="ai-btn ai-btn-primary" data-test="generate" :disabled="!canGenerate || !consented" @click="runGenerate">
          {{ isGenerating ? 'Đang tạo...' : draft || ideas.length ? 'Tạo lại' : 'Tạo nội dung' }}
        </button>

        <p v-if="isGenerating" class="ai-muted" role="status">AI đang viết, vui lòng đợi trong giây lát...</p>
        <p v-if="error" class="ai-error" role="alert">{{ error }}</p>
        <p v-if="lastCharge" class="ai-muted">{{ lastCharge }}</p>

        <ul v-if="ideas.length" class="ai-ideas">
          <li v-for="(idea, index) in ideas" :key="index">
            <strong>{{ idea.title }}</strong>
            <p>{{ idea.description }}</p>
            <button type="button" class="ai-link" :disabled="isGenerating" @click="useIdea(idea)">Phát triển ý tưởng này</button>
          </li>
        </ul>

        <p v-if="draft && autoFilled" class="ai-muted" role="status" data-test="filled">
          Đã điền vào ô "Nội dung bài viết" bên dưới. Bạn sửa trực tiếp ở đó, hãy kiểm tra trước khi đăng.
        </p>
        <div v-else-if="draft" class="ai-preview">
          <label class="ai-field">
            <span>Bản nháp (bạn có thể sửa trước khi áp dụng)</span>
            <textarea v-model="draft" rows="8" data-test="draft"></textarea>
          </label>
          <p class="ai-muted">AI có thể sai. Hãy kiểm tra trước khi đăng.</p>

          <div v-if="askHow" class="ai-choice">
            <span>Ô nội dung đang có chữ:</span>
            <button type="button" class="ai-btn" @click="apply('replace')">Thay thế</button>
            <button type="button" class="ai-btn" :disabled="appendTooLong" @click="apply('append')">Chèn vào cuối</button>
            <button type="button" class="ai-link" @click="askHow = false">Hủy</button>
            <small v-if="appendTooLong">Chèn thêm sẽ vượt {{ MAX_POST_LENGTH }} ký tự.</small>
          </div>
          <button v-else type="button" class="ai-btn ai-btn-primary" data-test="apply" @click="requestApply">Áp dụng vào bài viết</button>
        </div>

        <button v-if="canUndo" type="button" class="ai-link" data-test="undo" @click="restore">Hoàn tác nội dung vừa áp dụng</button>
      </template>
    </div>
  </section>
</template>

<style scoped>
.ai-post {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  /* The modal body is a flex column: keep the panel from being squeezed. */
  flex-shrink: 0;
}

.ai-toggle {
  width: 100%;
  display: flex;
  justify-content: space-between;
  padding: var(--spacing-sm);
  background: none;
  border: none;
  color: var(--color-text-primary);
  font-weight: var(--font-weight-bold);
  cursor: pointer;
}

.ai-panel {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding: 0 var(--spacing-sm) var(--spacing-sm);
}

.ai-panel p {
  margin: 0;
}

.ai-notice,
.ai-ideas li {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-elevated);
  padding: var(--spacing-sm);
}

.ai-notice {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--spacing-xs);
}

.ai-modes,
.ai-choice {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.ai-chip,
.ai-btn {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-elevated);
  color: var(--color-text-primary);
  padding: 6px 12px;
  cursor: pointer;
}

.ai-consent-btn {
  font-weight: var(--font-weight-bold);
  padding: 8px 20px;
}

.ai-required {
  color: var(--color-danger);
}

.ai-chip.active,
.ai-btn-primary {
  background: var(--color-primary);
  border-color: var(--color-primary);
  color: #fff;
}

.ai-btn:disabled,
.ai-chip:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.ai-link {
  align-self: flex-start;
  background: none;
  border: none;
  padding: 0;
  color: var(--color-primary);
  text-decoration: underline;
  cursor: pointer;
}

.ai-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
  gap: var(--spacing-sm);
}

.ai-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.ai-field textarea,
.ai-field select {
  width: 100%;
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  color: var(--color-text-primary);
  padding: 8px;
  font: inherit;
}

.ai-field small,
.ai-muted {
  color: var(--color-text-muted);
}

.ai-cost {
  font-weight: var(--font-weight-bold);
}

.ai-error {
  color: var(--color-danger);
}

.ai-ideas {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.ai-preview {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}
</style>
