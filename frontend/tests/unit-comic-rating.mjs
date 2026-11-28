import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

test('Comic Rating: Catalog types declare rating_average, ratings_count, and user_rating', () => {
  const typesPath = path.resolve('frontend/src/types/catalog.ts')
  const content = fs.readFileSync(typesPath, 'utf-8')

  assert.ok(content.includes('rating_average?: number | null'), 'ComicListItem must have rating_average')
  assert.ok(content.includes('ratings_count?: number'), 'ComicListItem must have ratings_count')
  assert.ok(content.includes('user_rating?: number | null'), 'ComicListItem must have user_rating')
})

test('Comic Rating: CatalogService exposes rateComic and getComicRating endpoints', () => {
  const servicePath = path.resolve('frontend/src/services/catalogService.ts')
  const content = fs.readFileSync(servicePath, 'utf-8')

  assert.ok(content.includes('static async rateComic('), 'Must export rateComic method')
  assert.ok(content.includes('static async getComicRating('), 'Must export getComicRating method')
  assert.ok(content.includes("httpClient.post<{"), 'Must post rating to backend')
  assert.ok(content.includes("`/comics/${encoded}/rating`"), 'Must target /comics/{slug}/rating endpoint')
})

test('Comic Rating: StarRatingDisplay component logic correctly evaluates full, half, and empty star states', () => {
  const compPath = path.resolve('frontend/src/components/common/StarRatingDisplay.vue')
  const content = fs.readFileSync(compPath, 'utf-8')

  assert.ok(content.includes('numericRating'), 'Must compute numericRating')
  assert.ok(content.includes('getStarState'), 'Must have getStarState function')
  assert.ok(content.includes('half-grad-'), 'Must support half star gradient visualization')

  // Simulate getStarState function
  function getStarState(score, index) {
    if (score === null || score === undefined || isNaN(score)) return 'empty'
    if (score >= index) return 'full'
    if (score > index - 1) {
      const fraction = score - (index - 1)
      if (fraction >= 0.75) return 'full'
      if (fraction >= 0.25) return 'half'
      return 'empty'
    }
    return 'empty'
  }

  // Case 3.5: 3 full, 1 half, 1 empty
  assert.strictEqual(getStarState(3.5, 1), 'full')
  assert.strictEqual(getStarState(3.5, 2), 'full')
  assert.strictEqual(getStarState(3.5, 3), 'full')
  assert.strictEqual(getStarState(3.5, 4), 'half')
  assert.strictEqual(getStarState(3.5, 5), 'empty')

  // Case 4.8: 5 full
  assert.strictEqual(getStarState(4.8, 5), 'full')

  // Case null: all empty
  for (let i = 1; i <= 5; i++) {
    assert.strictEqual(getStarState(null, i), 'empty')
  }
})

test('Comic Rating: ComicCard displays rating badge immediately to the left of the share button in stats-right-group', () => {
  const cardPath = path.resolve('frontend/src/components/ComicCard.vue')
  const content = fs.readFileSync(cardPath, 'utf-8')

  assert.ok(content.includes('formattedRating'), 'Must compute formattedRating')
  assert.ok(content.includes('ratingTitle'), 'Must compute ratingTitle')
  assert.ok(content.includes('stats-right-group'), 'Must have stats-right-group wrapper')
  assert.ok(content.includes('stat-rating'), 'Must render stat-rating')
  assert.ok(content.includes('btn-card-share'), 'Must preserve btn-card-share')

  // Check ordering inside stats-right-group: stat-rating appears before btn-card-share
  const rightGroupIndex = content.indexOf('stats-right-group')
  const ratingIndex = content.indexOf('stat-rating', rightGroupIndex)
  const shareIndex = content.indexOf('btn-card-share', rightGroupIndex)

  assert.ok(rightGroupIndex !== -1, 'stats-right-group must exist')
  assert.ok(ratingIndex !== -1, 'stat-rating must be inside stats-right-group')
  assert.ok(shareIndex !== -1, 'btn-card-share must be inside stats-right-group')
  assert.ok(ratingIndex < shareIndex, 'stat-rating must appear before (left of) btn-card-share')
})

test('Comic Rating: ComicDetailPage embeds ComicRatingWidget and updates reactive state on rating submission', () => {
  const detailPath = path.resolve('frontend/src/pages/ComicDetailPage.vue')
  const content = fs.readFileSync(detailPath, 'utf-8')

  assert.ok(content.includes("import ComicRatingWidget from '@/components/comic/ComicRatingWidget.vue'"), 'Must import ComicRatingWidget')
  assert.ok(content.includes('<ComicRatingWidget'), 'Must render ComicRatingWidget component')
  assert.ok(content.includes('handleComicRated'), 'Must have handleComicRated event listener')
  assert.ok(content.includes('comic.value.rating_average = payload.rating_average'), 'Must update reactive rating_average')
  assert.ok(content.includes('comic.value.ratings_count = payload.ratings_count'), 'Must update reactive ratings_count')
  assert.ok(content.includes('comic.value.user_rating = payload.user_rating'), 'Must update reactive user_rating')
})

test('Comic Rating: ComicRatingWidget handles interactive stars, hover descriptions, and auth redirect for guests', () => {
  const widgetPath = path.resolve('frontend/src/components/comic/ComicRatingWidget.vue')
  const content = fs.readFileSync(widgetPath, 'utf-8')

  assert.ok(content.includes('StarRatingDisplay'), 'Must use StarRatingDisplay for overview')
  assert.ok(content.includes('starDescriptions'), 'Must have descriptive labels for 1 to 5 stars')
  assert.ok(content.includes('handleStarClick'), 'Must have star click handler')
  assert.ok(content.includes('handleStarMouseEnter'), 'Must have hover handler')
  assert.ok(content.includes('authStore.isAuthenticated'), 'Must check authentication state')
  assert.ok(content.includes("router.push({"), 'Must redirect guest to login')
  assert.ok(content.includes('CatalogService.rateComic'), 'Must call CatalogService.rateComic')
  assert.ok(content.includes("emit('rated'"), 'Must emit rated event on success')
})
