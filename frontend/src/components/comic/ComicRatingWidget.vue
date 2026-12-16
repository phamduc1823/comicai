<script setup lang="ts">
import { ref, computed } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { CatalogService } from '@/services/catalogService'
import { getErrorMessage } from '@/services/httpClient'
import StarRatingDisplay from '@/components/common/StarRatingDisplay.vue'

interface Props {
  comicId: number
  comicSlug: string
  ratingAverage: number | null | undefined
  ratingsCount: number | undefined
  userRating: number | null | undefined
}

const props = defineProps<Props>()

const emit = defineEmits<{
  (
    e: 'rated',
    payload: {
      rating_average: number | null
      ratings_count: number
      user_rating: number
    }
  ): void
}>()

const router = useRouter()
const route = useRoute()
const authStore = useAuthStore()

// Interaction state
const hoveredStar = ref<number | null>(null)
const isSubmitting = ref(false)
const successFeedback = ref<string | null>(null)
const errorFeedback = ref<string | null>(null)

let feedbackTimeout: ReturnType<typeof setTimeout> | null = null

const starDescriptions: Record<number, string> = {
  1: '1 sao — Rất tệ',
  2: '2 sao — Dưới trung bình',
  3: '3 sao — Bình thường',
  4: '4 sao — Hay',
  5: '5 sao — Tuyệt vời',
}

const activeHoverText = computed(() => {
  if (hoveredStar.value !== null) {
    return starDescriptions[hoveredStar.value] || `${hoveredStar.value} sao`
  }
  if (props.userRating) {
    return `Bạn đã đánh giá ${props.userRating} sao (Bấm để thay đổi)`
  }
  return authStore.isAuthenticated ? 'Bấm để đánh giá tác phẩm này' : 'Đăng nhập để đánh giá'
})

function handleStarMouseEnter(star: number) {
  hoveredStar.value = star
}

function handleStarMouseLeave() {
  hoveredStar.value = null
}

async function handleStarClick(star: number) {
  // If guest, direct to login
  if (!authStore.isAuthenticated) {
    router.push({
      path: '/login',
      query: { redirect: route.fullPath },
    })
    return
  }

  if (isSubmitting.value) return

  isSubmitting.value = true
  successFeedback.value = null
  errorFeedback.value = null

  try {
    const res = await CatalogService.rateComic(props.comicId, star)
    emit('rated', {
      rating_average: res.data.rating_average,
      ratings_count: res.data.ratings_count,
      user_rating: res.data.user_rating,
    })

    successFeedback.value = `Cảm ơn bạn! Đã ghi nhận đánh giá ${star} sao.`

    if (feedbackTimeout) clearTimeout(feedbackTimeout)
    feedbackTimeout = setTimeout(() => {
      successFeedback.value = null
    }, 4000)
  } catch (err: unknown) {
    errorFeedback.value = getErrorMessage(err, 'Không thể gửi đánh giá. Vui lòng thử lại.')
    if (feedbackTimeout) clearTimeout(feedbackTimeout)
    feedbackTimeout = setTimeout(() => {
      errorFeedback.value = null
    }, 4000)
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <section class="comic-rating-widget" aria-label="Đánh giá truyện">
    <div class="rating-widget-card">
      <!-- Left / Overview: Average rating score and count -->
      <div class="rating-overview-box">
        <div class="overview-heading-row">
          <span class="overview-title">Đánh giá tác phẩm</span>
        </div>

        <div class="overview-score-row">
          <StarRatingDisplay
            :rating="ratingAverage"
            :ratings-count="ratingsCount ?? 0"
            size="lg"
            :show-score="true"
          />
        </div>
      </div>

      <!-- Right / Interactive: User rating interactive stars -->
      <div class="rating-interactive-box">
        <div class="interactive-header">
          <span class="interactive-title">Đánh giá của bạn</span>
          <span
            v-if="userRating"
            class="user-rated-badge"
            :title="'Bạn đã đánh giá ' + userRating + ' sao'"
          >
            <i class="fa-solid fa-star" aria-hidden="true"></i> {{ userRating }}/5
          </span>
        </div>

        <!-- Interactive 5-Star Buttons -->
        <div class="interactive-stars-row" role="radiogroup" aria-label="Chọn số sao đánh giá từ 1 đến 5">
          <button
            v-for="star in 5"
            :key="star"
            type="button"
            class="btn-star-select"
            :class="{
              'is-active': (hoveredStar !== null ? star <= hoveredStar : Boolean(userRating && star <= userRating)),
              'is-hovered': hoveredStar !== null && star <= hoveredStar,
            }"
            :aria-label="star + ' sao: ' + starDescriptions[star]"
            :disabled="isSubmitting"
            @mouseenter="handleStarMouseEnter(star)"
            @mouseleave="handleStarMouseLeave"
            @click="handleStarClick(star)"
          >
            <svg
              class="interactive-star-svg"
              viewBox="0 0 24 24"
              :fill="(hoveredStar !== null ? star <= hoveredStar : Boolean(userRating && star <= userRating)) ? 'currentColor' : 'none'"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
            </svg>
          </button>

          <!-- Spinner if submitting -->
          <span v-if="isSubmitting" class="submitting-spinner" aria-hidden="true"></span>
        </div>

        <!-- Descriptive Hover/State Caption -->
        <div class="interactive-caption" :class="{ 'text-active': hoveredStar !== null || Boolean(userRating) }">
          {{ activeHoverText }}
        </div>
      </div>
    </div>

    <!-- Feedback Message Alert -->
    <transition name="fade">
      <div v-if="successFeedback" class="rating-feedback-alert success" role="status">
        <i class="fa-solid fa-check" aria-hidden="true"></i> {{ successFeedback }}
      </div>
      <div v-else-if="errorFeedback" class="rating-feedback-alert error" role="alert">
        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ errorFeedback }}
      </div>
    </transition>
  </section>
</template>

<style scoped>
.comic-rating-widget {
  margin: var(--spacing-md) 0 var(--spacing-lg);
  width: 100%;
}

.rating-widget-card {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  background: var(--color-bg-card, #151e32);
  border: 1px solid var(--color-border, #1e293b);
  border-radius: var(--radius-lg, 12px);
  padding: var(--spacing-md) var(--spacing-lg);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.2);
}

@media (min-width: 680px) {
  .rating-widget-card {
    flex-direction: row;
    align-items: center;
    justify-content: space-between;
  }
}

.rating-overview-box {
  display: flex;
  flex-direction: column;
  gap: 6px;
  flex-shrink: 0;
}

.overview-heading-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.overview-title {
  font-size: var(--font-size-sm, 14px);
  font-weight: var(--font-weight-bold, 700);
  color: var(--color-text-secondary, #94a3b8);
  text-transform: uppercase;
  letter-spacing: 0.05em;
}

.rating-interactive-box {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

@media (min-width: 680px) {
  .rating-interactive-box {
    align-items: flex-end;
    text-align: right;
  }
}

.interactive-header {
  display: flex;
  align-items: center;
  gap: 8px;
}

.interactive-title {
  font-size: var(--font-size-sm, 14px);
  font-weight: var(--font-weight-semibold, 600);
  color: var(--color-text-primary, #f8fafc);
}

.user-rated-badge {
  font-size: 11px;
  font-weight: 700;
  color: #f59e0b;
  background: rgba(245, 158, 11, 0.15);
  border: 1px solid rgba(245, 158, 11, 0.3);
  padding: 1px 6px;
  border-radius: 9999px;
  line-height: 1.2;
}

.interactive-stars-row {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.btn-star-select {
  background: transparent;
  border: none;
  padding: 4px;
  color: #475569; /* Slate 600 inactive */
  cursor: pointer;
  border-radius: 4px;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: transform 0.15s ease, color 0.15s ease;
}

.btn-star-select:hover:not(:disabled) {
  transform: scale(1.2);
}

.interactive-star-svg {
  width: 26px;
  height: 26px;
  display: block;
}

.btn-star-select.is-active {
  color: #f59e0b; /* Amber 500 */
}

.btn-star-select.is-hovered {
  color: #fbbf24; /* Amber 400 */
}

.interactive-caption {
  font-size: var(--font-size-xs, 12px);
  color: var(--color-text-muted, #64748b);
  min-height: 16px;
  transition: color 0.15s ease;
}

.interactive-caption.text-active {
  color: #fcd34d;
}

.submitting-spinner {
  width: 14px;
  height: 14px;
  border: 2px solid rgba(245, 158, 11, 0.2);
  border-top-color: #f59e0b;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
  display: inline-block;
  margin-left: 4px;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

.rating-feedback-alert {
  margin-top: 6px;
  padding: 6px 12px;
  border-radius: var(--radius-md, 8px);
  font-size: var(--font-size-xs, 12px);
  font-weight: 500;
  display: flex;
  align-items: center;
  gap: 6px;
}

.rating-feedback-alert.success {
  background: rgba(16, 185, 129, 0.15);
  color: #34d399;
  border: 1px solid rgba(16, 185, 129, 0.3);
}

.rating-feedback-alert.error {
  background: rgba(239, 68, 68, 0.15);
  color: #f87171;
  border: 1px solid rgba(239, 68, 68, 0.3);
}

.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease, transform 0.2s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}
</style>
