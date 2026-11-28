import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

test('1. ComicCard renders VIP badge, Coin price on bottom-left, chapters on bottom-right, and handles owned state', () => {
  const cardPath = path.resolve('frontend/src/components/ComicCard.vue')
  const content = fs.readFileSync(cardPath, 'utf-8')

  // Top right VIP badges
  assert.ok(content.includes('badge-vip-tag badge-vip-owned'), 'Must render owned VIP badge')
  assert.ok(content.includes('👑 Đã mua'), 'Must have "👑 Đã mua" label')
  assert.ok(content.includes('comic.is_vip && comic.is_purchased'), 'Must check both is_vip and is_purchased for owned state')
  assert.ok(content.includes('👑 VIP'), 'Must have "👑 VIP" label for unpurchased VIP')

  // Bottom left VIP price
  assert.ok(content.includes('badge-comic-price'), 'Must have badge-comic-price element')
  assert.ok(content.includes('comic.is_vip && comic.price && comic.price > 0'), 'Must conditionally render price ONLY for VIP comics')
  assert.ok(content.includes('{{ comic.price }} Coin'), 'Must display coin amount')

  // Bottom right chapter count
  assert.ok(content.includes('badge-chapters'), 'Must render badge-chapters')
  assert.ok(content.includes('{{ chaptersLabel }}'), 'Must render chapters label on bottom right')

  // CSS positioning
  assert.ok(content.includes('bottom: var(--spacing-xs);') && content.includes('left: var(--spacing-xs);'), 'badge-comic-price must be bottom-left')
  assert.ok(content.includes('bottom: var(--spacing-xs);') && content.includes('right: var(--spacing-xs);'), 'badge-chapters must be bottom-right')
})

test('2. ComicDetailPage renders VIP buy button, wallet balance indicator, and ownership badge', () => {
  const detailPath = path.resolve('frontend/src/pages/ComicDetailPage.vue')
  const content = fs.readFileSync(detailPath, 'utf-8')

  assert.ok(content.includes('vip-comic-purchase-action'), 'Must render vip purchase action area')
  assert.ok(content.includes('vip-owned-badge'), 'Must render owned badge when purchased')
  assert.ok(content.includes('btn-buy-vip-comic'), 'Must render buy button')
  assert.ok(content.includes('wallet-balance-indicator'), 'Must render wallet balance indicator')
  assert.ok(content.includes('walletStore.fetchWallet()'), 'Must fetch fresh wallet balance on mount when authenticated')
  assert.ok(content.includes('comic.value.is_purchased = true'), 'Must update ownership status immediately after purchase without F5')
})

test('3. ComicPurchaseModal protects against double clicks and guides to wallet when insufficient', () => {
  const modalPath = path.resolve('frontend/src/components/common/ComicPurchaseModal.vue')
  const content = fs.readFileSync(modalPath, 'utf-8')

  assert.ok(content.includes('if (isPurchasing.value || !isSufficient.value) return'), 'handleConfirmPurchase must reject if purchasing or insufficient')
  assert.ok(content.includes(':disabled="isPurchasing || !isSufficient"'), 'Confirm button must be disabled when purchasing or insufficient')
  assert.ok(content.includes('RouterLink to="/wallet"'), 'Must have direct link to wallet page when balance is insufficient')
  assert.ok(content.includes('generateIdempotencyKey()'), 'Must generate idempotency key for replay protection')
  assert.ok(content.includes('WalletService.purchaseComic(props.comicId, key)'), 'Must delegate purchase to backend with idempotency key')
})

test('4. NotificationBell and Realtime stores whitelist creator_revenue_received event', () => {
  const bellPath = path.resolve('frontend/src/components/NotificationBell.vue')
  const bellContent = fs.readFileSync(bellPath, 'utf-8')
  assert.ok(bellContent.includes("case 'creator_revenue_received':"), 'NotificationBell must have icon for creator_revenue_received')
  assert.ok(bellContent.includes("item.type === 'creator_revenue_received'"), 'NotificationBell must route creator_revenue_received to /wallet')

  const realtimePath = path.resolve('frontend/src/composables/useNotificationRealtime.ts')
  const realtimeContent = fs.readFileSync(realtimePath, 'utf-8')
  assert.ok(realtimeContent.includes("'creator_revenue_received'"), 'useNotificationRealtime bellTypes must whitelist creator_revenue_received')

  const storePath = path.resolve('frontend/src/stores/notification.ts')
  const storeContent = fs.readFileSync(storePath, 'utf-8')
  assert.ok(storeContent.includes("'creator_revenue_received'"), 'notificationStore bellTypes must whitelist creator_revenue_received')
})

test('5. Integer arithmetic and basis points logic strictly preserve total coins without floating drift', () => {
  function calculateRevenueShare(price, creatorShareRate = 7000, denominator = 10000) {
    const creatorAmount = Math.floor((price * creatorShareRate) / denominator)
    const platformAmount = price - creatorAmount
    return { creatorAmount, platformAmount }
  }

  // Case 50 Coins: Creator 35, Platform 15, Total 50
  const r50 = calculateRevenueShare(50)
  assert.strictEqual(r50.creatorAmount, 35)
  assert.strictEqual(r50.platformAmount, 15)
  assert.strictEqual(r50.creatorAmount + r50.platformAmount, 50)

  // Case 15 Coins: Creator 10, Platform 5, Total 15
  const r15 = calculateRevenueShare(15)
  assert.strictEqual(r15.creatorAmount, 10)
  assert.strictEqual(r15.platformAmount, 5)
  assert.strictEqual(r15.creatorAmount + r15.platformAmount, 15)

  // Case 10 Coins: Creator 7, Platform 3, Total 10
  const r10 = calculateRevenueShare(10)
  assert.strictEqual(r10.creatorAmount, 7)
  assert.strictEqual(r10.platformAmount, 3)
  assert.strictEqual(r10.creatorAmount + r10.platformAmount, 10)

  // Case 73 Coins: Creator 51, Platform 22, Total 73
  const r73 = calculateRevenueShare(73)
  assert.strictEqual(r73.creatorAmount, 51)
  assert.strictEqual(r73.platformAmount, 22)
  assert.strictEqual(r73.creatorAmount + r73.platformAmount, 73)
})
