<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import ChatbotWindow from './ChatbotWindow.vue'
import { useAuthStore } from '@/stores/auth'
import { useChatbotStore } from '@/stores/chatbot'

const route = useRoute()
const auth = useAuthStore()
const store = useChatbotStore()

// No widget on the admin area or the sign-in forms.
const visible = computed(() => !/^\/(admin|login|register)(\/|$)/.test(route.path))
// These pages keep their own send or save button in the bottom-right corner.
const raised = computed(() => /^\/(chat|creator\/comics\/(create|\d+\/edit))\/?$/.test(route.path))

// The launcher can be dragged anywhere. Its place is kept as a share of the free space (0 to 1),
// so it stays on screen and near the same edge when the window size changes.
const STORAGE_KEY = 'chatbot-position'
const SIZE = 56
const GAP = 8
const DRAG_THRESHOLD = 5
const position = ref<{ x: number; y: number } | null>(null)
const viewport = ref({ width: 0, height: 0 })
let drag: { dx: number; dy: number; startX: number; startY: number } | null = null
let moved = false

function readPosition() {
  try {
    const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null')
    const valid = [saved?.x, saved?.y].every((v) => typeof v === 'number' && v >= 0 && v <= 1)
    return valid ? { x: saved.x as number, y: saved.y as number } : null
  } catch {
    return null
  }
}

const launcherStyle = computed(() => {
  if (!position.value) return undefined
  const { width, height } = viewport.value
  return {
    left: `${position.value.x * (width - SIZE)}px`,
    top: `${position.value.y * (height - SIZE)}px`,
    right: 'auto',
    bottom: 'auto',
  }
})

// Open the chat window towards the side of the screen that has more room.
const windowStyle = computed(() => {
  if (!position.value) return undefined
  const { width, height } = viewport.value
  const left = position.value.x * (width - SIZE)
  const top = position.value.y * (height - SIZE)
  const windowWidth = Math.min(380, width - 2 * GAP)
  const wanted = left + SIZE / 2 > width / 2 ? left + SIZE - windowWidth : left
  const above = top + SIZE / 2 > height / 2
  return {
    position: 'fixed' as const,
    left: `${Math.min(Math.max(wanted, GAP), width - windowWidth - GAP)}px`,
    ...(above ? { bottom: `${height - top + GAP}px` } : { top: `${top + SIZE + GAP}px` }),
    minHeight: '0',
    maxHeight: `${(above ? top : height - top - SIZE) - 2 * GAP}px`,
  }
})

function startDrag(event: PointerEvent) {
  moved = false
  if (event.button !== 0) return
  const button = event.currentTarget as HTMLElement
  const box = button.getBoundingClientRect()
  button.setPointerCapture(event.pointerId)
  drag = {
    dx: event.clientX - box.left,
    dy: event.clientY - box.top,
    startX: event.clientX,
    startY: event.clientY,
  }
}

function moveDrag(event: PointerEvent) {
  if (!drag) return
  if (!moved && Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY) < DRAG_THRESHOLD) return
  moved = true
  const share = (value: number, free: number) => Math.min(Math.max(value / free, 0), 1)
  position.value = {
    x: share(event.clientX - drag.dx, viewport.value.width - SIZE),
    y: share(event.clientY - drag.dy, viewport.value.height - SIZE),
  }
}

function endDrag() {
  if (drag && moved) {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(position.value))
    } catch {
      // Storage may be blocked: the new place then lasts until the page is reloaded.
    }
  }
  drag = null
}

function release() {
  const tapped = drag !== null && !moved
  endDrag()
  if (tapped) store.isOpen = !store.isOpen
}

// Taps are handled on release: phones can swallow the click that follows a quick swipe.
// A click without a pointer (detail 0) comes from the keyboard or a screen reader.
function handleClick(event: MouseEvent) {
  if (event.detail === 0) store.isOpen = !store.isOpen
}

function updateViewport() {
  viewport.value = { width: window.innerWidth, height: window.innerHeight }
}
onMounted(() => {
  updateViewport()
  position.value = readPosition()
  window.addEventListener('resize', updateViewport)
})
onUnmounted(() => window.removeEventListener('resize', updateViewport))

// Never carry one account's conversation over to another.
watch(
  () => auth.user?.id,
  () => store.reset()
)
</script>

<template>
  <div
    v-if="visible"
    class="floating-chatbot"
    :class="{ raised: raised && !position }"
    :style="launcherStyle"
    @keydown.esc="store.isOpen = false"
  >
    <ChatbotWindow v-if="store.isOpen" :style="windowStyle" />
    <button
      type="button"
      class="launcher"
      :aria-expanded="store.isOpen"
      aria-controls="chatbot-window"
      :aria-label="store.isOpen ? 'Đóng chatbot' : 'Mở chatbot BlueToon'"
      @pointerdown="startDrag"
      @pointermove="moveDrag"
      @pointerup="release"
      @pointercancel="endDrag"
      @click="handleClick"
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
  /* Let a finger drag the button instead of scrolling the page. */
  touch-action: none;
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
