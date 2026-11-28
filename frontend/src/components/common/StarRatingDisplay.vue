<script setup lang="ts">
import { computed } from 'vue'

interface Props {
  rating: number | null | undefined
  maxRating?: number
  size?: 'sm' | 'md' | 'lg'
  showScore?: boolean
  ratingsCount?: number | null
}

const props = withDefaults(defineProps<Props>(), {
  maxRating: 5,
  size: 'md',
  showScore: true,
  ratingsCount: null,
})

const numericRating = computed(() => {
  if (props.rating === null || props.rating === undefined || isNaN(Number(props.rating))) {
    return null
  }
  return Math.max(0, Math.min(props.maxRating, Number(props.rating)))
})

const formattedRating = computed(() => {
  if (numericRating.value === null) {
    return 'Chưa có'
  }
  return numericRating.value.toFixed(1)
})

const ariaLabel = computed(() => {
  if (numericRating.value === null) {
    return 'Chưa có đánh giá nào'
  }
  return `Đánh giá ${formattedRating.value} trên ${props.maxRating} sao`
})

/**
 * Returns star fill state for each position 1..maxRating:
 * 'full' | 'half' | 'empty'
 */
function getStarState(index: number): 'full' | 'half' | 'empty' {
  if (numericRating.value === null) {
    return 'empty'
  }
  const score = numericRating.value
  if (score >= index) {
    return 'full'
  }
  if (score > index - 1) {
    const fraction = score - (index - 1)
    if (fraction >= 0.75) return 'full'
    if (fraction >= 0.25) return 'half'
    return 'empty'
  }
  return 'empty'
}
</script>

<template>
  <div class="star-rating-display" :class="['size-' + size]" :aria-label="ariaLabel" role="img">
    <!-- 5 Stars Row -->
    <div class="stars-track">
      <span
        v-for="i in maxRating"
        :key="i"
        class="star-item"
        :class="['star-' + getStarState(i)]"
        aria-hidden="true"
      >
        <!-- Full Filled Star -->
        <svg
          v-if="getStarState(i) === 'full'"
          class="star-svg full"
          viewBox="0 0 24 24"
          fill="currentColor"
          stroke="currentColor"
          stroke-width="1.5"
        >
          <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
        </svg>

        <!-- Half Filled Star -->
        <svg
          v-else-if="getStarState(i) === 'half'"
          class="star-svg half"
          viewBox="0 0 24 24"
        >
          <defs>
            <linearGradient :id="'half-grad-' + i" x1="0" x2="100%" y1="0" y2="0">
              <stop offset="50%" stop-color="#f59e0b" />
              <stop offset="50%" stop-color="#334155" />
            </linearGradient>
          </defs>
          <polygon
            points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"
            :fill="'url(#half-grad-' + i + ')'"
            stroke="#f59e0b"
            stroke-width="1"
          />
        </svg>

        <!-- Empty Star -->
        <svg
          v-else
          class="star-svg empty"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="1.8"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
        </svg>
      </span>
    </div>

    <!-- Text Score & Count -->
    <div v-if="showScore" class="rating-text-group">
      <span class="rating-score-val">{{ formattedRating }}</span>
      <span class="rating-max-val">/ {{ maxRating }}</span>
      <span v-if="ratingsCount !== null && ratingsCount !== undefined" class="ratings-count">
        ({{ ratingsCount }} đánh giá)
      </span>
    </div>
  </div>
</template>

<style scoped>
.star-rating-display {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  line-height: 1;
}

.stars-track {
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

.star-item {
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.star-svg {
  display: block;
}

.star-svg.full {
  color: #f59e0b; /* Amber 500 */
}

.star-svg.empty {
  color: #475569; /* Slate 600 */
}

/* Sizing variations */
.size-sm .star-svg {
  width: 14px;
  height: 14px;
}
.size-sm .rating-score-val {
  font-size: 12px;
  font-weight: 600;
}
.size-sm .rating-max-val,
.size-sm .ratings-count {
  font-size: 11px;
}

.size-md .star-svg {
  width: 18px;
  height: 18px;
}
.size-md .rating-score-val {
  font-size: 15px;
  font-weight: 700;
}
.size-md .rating-max-val,
.size-md .ratings-count {
  font-size: 13px;
}

.size-lg .star-svg {
  width: 24px;
  height: 24px;
}
.size-lg .rating-score-val {
  font-size: 20px;
  font-weight: 800;
}
.size-lg .rating-max-val,
.size-lg .ratings-count {
  font-size: 14px;
}

.rating-text-group {
  display: inline-flex;
  align-items: baseline;
  gap: 4px;
}

.rating-score-val {
  color: #fcd34d; /* Amber 300 */
}

.rating-max-val {
  color: var(--color-text-muted, #94a3b8);
}

.ratings-count {
  color: var(--color-text-secondary, #cbd5e1);
  margin-left: 2px;
}
</style>
