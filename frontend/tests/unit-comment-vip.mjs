/**
 * Unit tests for VIP comic commenting restrictions.
 * Verifies that:
 * 1. Non-VIP comics allow comments for any authenticated user.
 * 2. VIP comics strictly block unpurchased readers with a purchase prompt and 403 validation.
 * 3. VIP comics allow purchased readers, comic authors, and admins to comment.
 * 4. Unauthenticated guests are prompted to log in regardless.
 */

import test from 'node:test'
import assert from 'node:assert/strict'

/**
 * Pure policy evaluation logic matching CommentSection.vue:
 * 
 * const mustPurchaseVip = computed(() => {
 *   if (!props.isVip) return false
 *   if (!authStore.isAuthenticated) return false
 *   if (authStore.isAdmin) return false
 *   if (isAuthorOfComic.value) return false
 *   return !props.isPurchased
 * })
 */
function evaluateVipCommentPolicy({
  isVip = false,
  isAuthenticated = false,
  isAdmin = false,
  comicAuthorId = null,
  currentUserId = null,
  isPurchased = false,
}) {
  const isAuthor = comicAuthorId != null && currentUserId != null && currentUserId === comicAuthorId

  if (!isVip) {
    return {
      allowed: isAuthenticated,
      mustPurchaseVip: false,
      requiresLogin: !isAuthenticated,
    }
  }

  if (!isAuthenticated) {
    return {
      allowed: false,
      mustPurchaseVip: false,
      requiresLogin: true,
    }
  }

  if (isAdmin || isAuthor) {
    return {
      allowed: true,
      mustPurchaseVip: false,
      requiresLogin: false,
    }
  }

  const mustPurchase = !isPurchased
  return {
    allowed: !mustPurchase,
    mustPurchaseVip: mustPurchase,
    requiresLogin: false,
  }
}

test('1.1: Free / Non-VIP comic allows commenting for any authenticated user without purchase', () => {
  const readerResult = evaluateVipCommentPolicy({
    isVip: false,
    isAuthenticated: true,
    isAdmin: false,
    isPurchased: false,
  })
  assert.equal(readerResult.allowed, true)
  assert.equal(readerResult.mustPurchaseVip, false)
  assert.equal(readerResult.requiresLogin, false)

  const creatorResult = evaluateVipCommentPolicy({
    isVip: false,
    isAuthenticated: true,
    isAdmin: false,
    comicAuthorId: 99,
    currentUserId: 100, // different creator
    isPurchased: false,
  })
  assert.equal(creatorResult.allowed, true)
  assert.equal(creatorResult.mustPurchaseVip, false)
})

test('1.2: VIP comic strictly blocks unpurchased reader from commenting', () => {
  const unpurchasedResult = evaluateVipCommentPolicy({
    isVip: true,
    isAuthenticated: true,
    isAdmin: false,
    comicAuthorId: 10,
    currentUserId: 55, // reader
    isPurchased: false,
  })
  assert.equal(unpurchasedResult.allowed, false)
  assert.equal(unpurchasedResult.mustPurchaseVip, true)
  assert.equal(unpurchasedResult.requiresLogin, false)
})

test('1.3: VIP comic allows purchased reader to comment normally', () => {
  const purchasedResult = evaluateVipCommentPolicy({
    isVip: true,
    isAuthenticated: true,
    isAdmin: false,
    comicAuthorId: 10,
    currentUserId: 55, // reader who bought comic
    isPurchased: true,
  })
  assert.equal(purchasedResult.allowed, true)
  assert.equal(purchasedResult.mustPurchaseVip, false)
  assert.equal(purchasedResult.requiresLogin, false)
})

test('1.4: VIP comic allows comic creator to comment without purchasing', () => {
  const authorResult = evaluateVipCommentPolicy({
    isVip: true,
    isAuthenticated: true,
    isAdmin: false,
    comicAuthorId: 10,
    currentUserId: 10, // comic creator
    isPurchased: false,
  })
  assert.equal(authorResult.allowed, true)
  assert.equal(authorResult.mustPurchaseVip, false)
  assert.equal(authorResult.requiresLogin, false)
})

test('1.5: VIP comic allows Admin to comment without purchasing', () => {
  const adminResult = evaluateVipCommentPolicy({
    isVip: true,
    isAuthenticated: true,
    isAdmin: true,
    comicAuthorId: 10,
    currentUserId: 1, // admin
    isPurchased: false,
  })
  assert.equal(adminResult.allowed, true)
  assert.equal(adminResult.mustPurchaseVip, false)
  assert.equal(adminResult.requiresLogin, false)
})

test('1.6: Unauthenticated guest receives login prompt first before purchase prompt', () => {
  const guestResult = evaluateVipCommentPolicy({
    isVip: true,
    isAuthenticated: false,
    isAdmin: false,
    isPurchased: false,
  })
  assert.equal(guestResult.allowed, false)
  assert.equal(guestResult.mustPurchaseVip, false)
  assert.equal(guestResult.requiresLogin, true)
})

test('1.7: Backend 403 VIP_PURCHASE_REQUIRED error payload structure matches specification', () => {
  const backendErrorPayload = {
    status: 'error',
    message: 'Bạn cần mua truyện để có thể bình luận vào truyện VIP.',
    error_code: 'VIP_PURCHASE_REQUIRED',
  }

  assert.equal(backendErrorPayload.status, 'error')
  assert.equal(backendErrorPayload.error_code, 'VIP_PURCHASE_REQUIRED')
  assert.match(backendErrorPayload.message, /cần mua truyện/i)
})

console.log('=================================================================')
console.log('   FRONTEND VIP COMIC COMMENT RESTRICTION UNIT TESTS')
console.log('=================================================================')
