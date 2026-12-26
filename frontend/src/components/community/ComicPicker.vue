<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { CatalogService } from '@/services/catalogService'
import type { ComicListItem } from '@/types/catalog'

const props = defineProps<{
  modelValue: number | null
  /** Comics already loaded by the form; shown before anything is typed. */
  comics: ComicListItem[]
  emptyLabel: string
  /** Title of the selected comic when it is not in `comics` (e.g. an old post). */
  fallbackTitle?: string
  disabled?: boolean
  id?: string
  /** Show the list over the page instead of pushing the content below it down. */
  floating?: boolean
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: number | null): void
  (e: 'found', comic: ComicListItem): void
}>()

const root = ref<HTMLElement | null>(null)
const searchInput = ref<HTMLInputElement | null>(null)
const isOpen = ref(false)
const query = ref('')
const results = ref<ComicListItem[]>([])
const isSearching = ref(false)
const failed = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let latest = 0

const selectedTitle = computed(
  () => props.comics.find((c) => c.id === props.modelValue)?.title ?? props.fallbackTitle ?? `Truyện #${props.modelValue}`
)
const options = computed(() => (query.value.trim() ? results.value : props.comics))

function onSearch() {
  clearTimeout(timer)
  failed.value = false
  const term = query.value.trim()
  const ticket = ++latest
  results.value = []
  isSearching.value = !!term
  if (!term) return

  timer = setTimeout(async () => {
    try {
      const response = await CatalogService.getComics({ q: term, per_page: 20 })
      // A slower, older search must not replace a newer one.
      if (ticket === latest) results.value = response.data || []
    } catch {
      if (ticket === latest) failed.value = true
    } finally {
      if (ticket === latest) isSearching.value = false
    }
  }, 300)
}

function close() {
  isOpen.value = false
  document.removeEventListener('mousedown', onOutside)
}

function onOutside(event: MouseEvent) {
  if (!root.value?.contains(event.target as Node)) close()
}

async function toggle() {
  if (isOpen.value) return close()
  isOpen.value = true
  query.value = ''
  onSearch()
  document.addEventListener('mousedown', onOutside)
  await nextTick()
  searchInput.value?.focus()
}

function choose(comic: ComicListItem | null) {
  if (comic) emit('found', comic)
  emit('update:modelValue', comic?.id ?? null)
  close()
}

onBeforeUnmount(() => {
  clearTimeout(timer)
  if (typeof document !== 'undefined') close()
})
</script>

<template>
  <!-- Escape closes only this list, not the whole post form. -->
  <div ref="root" class="picker" :class="{ 'picker--floating': floating }" @keydown.esc="isOpen && ($event.stopPropagation(), close())">
    <button :id="id" type="button" class="picker-trigger" :disabled="disabled" :aria-expanded="isOpen" @click="toggle">
      <span class="picker-value">{{ modelValue === null ? emptyLabel : selectedTitle }}</span>
      <span aria-hidden="true"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></span>
    </button>

    <div v-if="isOpen && !disabled" class="picker-panel">
      <!-- Enter must not submit the post form around this field. -->
      <input
        ref="searchInput"
        v-model="query"
        type="search"
        class="picker-search"
        placeholder="Tìm tên truyện..."
        aria-label="Tìm tên truyện"
        @input="onSearch"
        @keydown.enter.prevent="options[0] && choose(options[0])"
      />
      <ul class="picker-list">
        <li>
          <button type="button" class="picker-option" @click="choose(null)">{{ emptyLabel }}</button>
        </li>
        <li v-for="comic in options" :key="comic.id">
          <button type="button" class="picker-option" :class="{ active: comic.id === modelValue }" @click="choose(comic)">
            {{ comic.title }}
          </button>
        </li>
      </ul>
      <p v-if="isSearching" class="picker-note">Đang tìm...</p>
      <p v-else-if="failed" class="picker-note">Không tìm được. Vui lòng thử lại.</p>
      <p v-else-if="query.trim() && !options.length" class="picker-note">Không có truyện phù hợp.</p>
    </div>
  </div>
</template>

<style scoped>
.picker {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.picker-trigger,
.picker-search {
  width: 100%;
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  color: var(--color-text-primary);
  padding: 8px;
  font: inherit;
}

.picker-trigger {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  cursor: pointer;
  text-align: left;
}

.picker-trigger:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.picker-value {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}

/* In the flow, not floating: the scrolling modal body would clip an overlay. */
.picker-panel {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-surface);
  padding: 6px;
}

.picker--floating {
  position: relative;
}

.picker--floating .picker-panel {
  position: absolute;
  top: calc(100% + 4px);
  right: 0;
  z-index: 30;
  width: 100%;
  min-width: min(300px, 80vw);
  box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
}

.picker--floating .picker-list {
  max-height: 300px;
}

.picker-list {
  list-style: none;
  margin: 6px 0 0;
  padding: 0;
  max-height: 180px;
  overflow-y: auto;
}

.picker-option {
  width: 100%;
  text-align: left;
  background: none;
  border: none;
  color: var(--color-text-primary);
  padding: 6px 8px;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.picker-option:hover,
.picker-option:focus-visible,
.picker-option.active {
  background: var(--color-bg-elevated);
}

.picker-note {
  margin: 4px 8px;
  color: var(--color-text-muted);
}
</style>
