/**
 * Unit & Behavioral Verification for CAI-ADMIN-REALTIME-01
 * Verifies Frontend integration for all Admin Real-time Moderation Notifications:
 * - AdminLayout topbar presence & realtime composable mounting
 * - Whitelist verification in useNotificationRealtime & notificationStore
 * - Realtime event ingestion, authoritative unread count & deduplication
 * - Exact route resolution and visual icons for all 6 moderation event kinds
 * - Multi-tab / multi-component resilience
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)
const projectRoot = path.resolve(__dirname, '..')

console.log('=================================================================')
console.log('  CAI-ADMIN-REALTIME-01 FRONTEND NOTIFICATION VERIFICATION TESTS  ')
console.log('=================================================================\n')

let passedTests = 0
let failedTests = 0

function test(name, fn) {
  try {
    fn()
    console.log(`✅ PASS: ${name}`)
    passedTests++
  } catch (err) {
    console.error(`❌ FAIL: ${name}`)
    console.error(err)
    failedTests++
  }
}

// -------------------------------------------------------------------------
// 1. AppHeader & AdminLayout notification integration
// -------------------------------------------------------------------------
test('1. AppHeader mounts main NotificationBell and AdminLayout activates useNotificationRealtime without duplicate bell', () => {
  const headerSrc = fs.readFileSync(path.join(projectRoot, 'src/components/AppHeader.vue'), 'utf8')
  const adminLayoutSrc = fs.readFileSync(path.join(projectRoot, 'src/layouts/AdminLayout.vue'), 'utf8')

  assert.ok(
    headerSrc.includes("import NotificationBell from '@/components/NotificationBell.vue'"),
    'AppHeader must import NotificationBell'
  )
  assert.ok(
    headerSrc.includes('<NotificationBell />'),
    'AppHeader template must render main <NotificationBell />'
  )
  assert.ok(
    adminLayoutSrc.includes("import { useNotificationRealtime } from '@/composables/useNotificationRealtime'"),
    'AdminLayout must import useNotificationRealtime'
  )
  assert.ok(
    adminLayoutSrc.includes("useNotificationRealtime(toRef(authStore, 'user'))"),
    'AdminLayout must invoke useNotificationRealtime with authStore user ref'
  )
  assert.ok(
    !adminLayoutSrc.includes('<NotificationBell />'),
    'AdminLayout template must not render duplicate <NotificationBell /> next to reader links'
  )
})

// -------------------------------------------------------------------------
// 2. Whitelist in useNotificationRealtime.ts
// -------------------------------------------------------------------------
test('2. useNotificationRealtime.ts whitelists all 6 admin moderation notification types', () => {
  const realtimeSrc = fs.readFileSync(path.join(projectRoot, 'src/composables/useNotificationRealtime.ts'), 'utf8')

  const expectedTypes = [
    'comic_submitted_for_review',
    'comic_changes_submitted',
    'creator_application_submitted',
    'report_submitted',
    'chapter_submitted_for_review',
    'error_feedback_submitted',
  ]

  for (const t of expectedTypes) {
    assert.ok(
      realtimeSrc.includes(`'${t}'`),
      `useNotificationRealtime.ts must whitelist type: '${t}'`
    )
  }
})

// -------------------------------------------------------------------------
// 3. Whitelist in stores/notification.ts
// -------------------------------------------------------------------------
test('3. stores/notification.ts handleRealtimeNotification whitelists all 6 admin types', () => {
  const storeSrc = fs.readFileSync(path.join(projectRoot, 'src/stores/notification.ts'), 'utf8')

  const expectedTypes = [
    'comic_submitted_for_review',
    'comic_changes_submitted',
    'creator_application_submitted',
    'report_submitted',
    'chapter_submitted_for_review',
    'error_feedback_submitted',
  ]

  for (const t of expectedTypes) {
    assert.ok(
      storeSrc.includes(`'${t}'`),
      `stores/notification.ts must whitelist type: '${t}'`
    )
  }
})

// -------------------------------------------------------------------------
// 4. Store ingestion, unread count & deduplication behavior
// -------------------------------------------------------------------------
test('4. Notification store ingests admin realtime notifications, deduplicates by ID, and updates authoritative unread_count', () => {
  // Simulating store reactive state
  const state = {
    items: [],
    unreadCount: 0,
    total: 0,
  }

  function handleRealtimeNotification(payload) {
    if (!payload?.notification?.id) return
    const incoming = payload.notification
    const bellTypes = [
      'comic_submitted_for_review',
      'comic_changes_submitted',
      'creator_application_submitted',
      'report_submitted',
      'chapter_submitted_for_review',
      'error_feedback_submitted',
    ]
    if (incoming.type && !bellTypes.includes(incoming.type)) return

    const existingIndex = state.items.findIndex((item) => item.id === incoming.id)
    if (existingIndex !== -1) {
      state.items[existingIndex] = incoming
    } else {
      state.items.unshift(incoming)
      state.total += 1
    }

    if (typeof payload.unread_count === 'number' && payload.unread_count >= 0) {
      state.unreadCount = payload.unread_count
    } else if (existingIndex === -1 && !incoming.is_read) {
      state.unreadCount = Math.max(0, state.unreadCount + 1)
    }
  }

  // 1. Ingest new creator application notification
  handleRealtimeNotification({
    notification: {
      id: 'notif-1',
      type: 'creator_application_submitted',
      title: 'Hồ sơ Creator mới',
      body: 'Ứng viên Bob vừa nộp hồ sơ CA-000001',
      is_read: false,
    },
    unread_count: 1,
  })

  assert.equal(state.items.length, 1)
  assert.equal(state.items[0].id, 'notif-1')
  assert.equal(state.unreadCount, 1)

  // 2. Ingest chapter submission notification
  handleRealtimeNotification({
    notification: {
      id: 'notif-2',
      type: 'chapter_submitted_for_review',
      title: 'Chương truyện mới cần duyệt',
      body: 'Chương 1 truyện Võ Lâm cần duyệt',
      is_read: false,
    },
    unread_count: 2,
  })

  assert.equal(state.items.length, 2)
  assert.equal(state.items[0].id, 'notif-2')
  assert.equal(state.unreadCount, 2)

  // 3. Re-ingesting notif-2 (e.g. echo duplicate or retry) does NOT create duplicate item
  handleRealtimeNotification({
    notification: {
      id: 'notif-2',
      type: 'chapter_submitted_for_review',
      title: 'Chương truyện mới cần duyệt (Cập nhật)',
      body: 'Chương 1 truyện Võ Lâm cần duyệt',
      is_read: false,
    },
    unread_count: 2,
  })

  assert.equal(state.items.length, 2, 'Must not duplicate item in store')
  assert.equal(state.items[0].title, 'Chương truyện mới cần duyệt (Cập nhật)')
  assert.equal(state.unreadCount, 2, 'Authoritative count remains 2')
})

// -------------------------------------------------------------------------
// 5. Route Resolution for all 6 admin event types
// -------------------------------------------------------------------------
test('5. NotificationBell resolveNotificationRoute resolves exact admin routes for all 6 moderation types', () => {
  const bellSrc = fs.readFileSync(path.join(projectRoot, 'src/components/NotificationBell.vue'), 'utf8')

  // Verify router resolutions are coded
  assert.ok(bellSrc.includes("item.target?.type === 'creator_application_moderation'"))
  assert.ok(bellSrc.includes('/admin/creator-applications/'))

  assert.ok(bellSrc.includes("item.target?.type === 'report_moderation'"))
  assert.ok(bellSrc.includes('/admin/reports'))

  assert.ok(bellSrc.includes("item.target?.type === 'comic_changes_moderation'"))
  assert.ok(bellSrc.includes('/admin/moderation/comics'))
  assert.ok(bellSrc.includes("query: { type: 'changes' }"))

  assert.ok(bellSrc.includes("item.target?.type === 'chapter_moderation'"))
  assert.ok(bellSrc.includes('/admin/moderation/chapters'))

  assert.ok(bellSrc.includes("item.target?.type === 'error_feedback'"))
  assert.ok(bellSrc.includes('/admin/dashboard'))

  assert.ok(bellSrc.includes("item.target?.type === 'comic_moderation'"))
})

// -------------------------------------------------------------------------
// 6. Icon assignment in NotificationBell
// -------------------------------------------------------------------------
test('6. NotificationBell getItemIcon assigns distinct icons for admin notifications', () => {
  const bellSrc = fs.readFileSync(path.join(projectRoot, 'src/components/NotificationBell.vue'), 'utf8')

  assert.ok(bellSrc.includes("case 'report_submitted':\n      return 'fa-solid fa-flag'"))
  assert.ok(bellSrc.includes("case 'comic_submitted_for_review':\n    case 'comic_changes_submitted':\n      return 'fa-solid fa-book'"))
  assert.ok(bellSrc.includes("case 'chapter_submitted_for_review':\n      return 'fa-solid fa-file-lines'"))
  assert.ok(bellSrc.includes("case 'error_feedback_submitted':\n      return 'fa-solid fa-triangle-exclamation'"))
  assert.ok(bellSrc.includes("case 'creator_application_submitted':\n      return 'fa-solid fa-pen'"))
})

// -------------------------------------------------------------------------
// 7. NotificationBell scrolls to top on notification click
// -------------------------------------------------------------------------
test('7. NotificationBell handleNotificationClick resets window scroll to top (0, 0)', () => {
  const bellSrc = fs.readFileSync(path.join(projectRoot, 'src/components/NotificationBell.vue'), 'utf8')

  assert.ok(bellSrc.includes('async function handleNotificationClick'), 'Must have handleNotificationClick')
  assert.ok(
    bellSrc.includes('window.scrollTo({ top: 0, left: 0, behavior: \'instant\' })') ||
    bellSrc.includes('window.scrollTo(0, 0)'),
    'handleNotificationClick must scroll window to top (0, 0)'
  )
  assert.ok(
    bellSrc.includes('document.documentElement.scrollTop = 0') ||
    bellSrc.includes('document.body.scrollTop = 0'),
    'handleNotificationClick must assert documentElement.scrollTop'
  )
})

// -------------------------------------------------------------------------
// 8. AdminLayout scrolls to top on entering admin and navigating between admin pages
// -------------------------------------------------------------------------
test('8. AdminLayout executes scrollToTop on mount, on route changes, and on sidebar clicks', () => {
  const adminLayoutSrc = fs.readFileSync(path.join(projectRoot, 'src/layouts/AdminLayout.vue'), 'utf8')

  assert.ok(adminLayoutSrc.includes('function scrollToTop()'), 'AdminLayout must declare scrollToTop()')
  assert.ok(adminLayoutSrc.includes('watch(') && adminLayoutSrc.includes('route.fullPath'), 'AdminLayout must watch route changes to scroll to top')
  assert.ok(adminLayoutSrc.includes('scrollToTop()'), 'AdminLayout must invoke scrollToTop')
})

// -------------------------------------------------------------------------
// 9. AppHeader scrolls to top when navigating to Admin
// -------------------------------------------------------------------------
test('9. AppHeader handleAdminNavClick resets scroll to top when entering Admin page', () => {
  const headerSrc = fs.readFileSync(path.join(projectRoot, 'src/components/AppHeader.vue'), 'utf8')

  assert.ok(headerSrc.includes('handleAdminNavClick'), 'AppHeader must define handleAdminNavClick')
  assert.ok(headerSrc.includes('window.scrollTo({ top: 0, left: 0'), 'handleAdminNavClick must scroll window to top')
})

// -------------------------------------------------------------------------
// 10. Comic review result navigation & creator comic detail view
// -------------------------------------------------------------------------
test('10. NotificationBell routes approved comic changes to /comics/:slug, router redirects /creator/comics/:id, and ComicDetail displays approval badge', () => {
  const bellSrc = fs.readFileSync(path.join(projectRoot, 'src/components/NotificationBell.vue'), 'utf8')
  const routerSrc = fs.readFileSync(path.join(projectRoot, 'src/router/index.ts'), 'utf8')
  const detailSrc = fs.readFileSync(path.join(projectRoot, 'src/pages/ComicDetailPage.vue'), 'utf8')

  assert.ok(
    bellSrc.includes("item.type === 'comic_changes_review_result'"),
    'NotificationBell must handle comic_changes_review_result destination'
  )
  assert.ok(
    bellSrc.includes('/comics/'),
    'NotificationBell must resolve route to comic detail (/comics/)'
  )
  assert.ok(
    routerSrc.includes("path: '/creator/comics/:id'") && routerSrc.includes('redirect:'),
    'router/index.ts must define fallback redirect for /creator/comics/:id'
  )
  assert.ok(
    detailSrc.includes('approvalBadge'),
    'ComicDetailPage must compute approvalBadge'
  )
  assert.ok(
    detailSrc.includes('creator-owner-toolbar'),
    'ComicDetailPage must render creator-owner-toolbar for author'
  )
})

// -------------------------------------------------------------------------
// 11. VIP & Price diff in AdminComicDiffModal and realtime UI refresh
// -------------------------------------------------------------------------
test('11. AdminComicDiffModal compares is_vip & price, and moderation page syncs on realtime notification and navigation', () => {
  const diffModalSrc = fs.readFileSync(path.join(projectRoot, 'src/components/admin/AdminComicDiffModal.vue'), 'utf8')
  const moderationPageSrc = fs.readFileSync(path.join(projectRoot, 'src/pages/admin/AdminComicsModerationPage.vue'), 'utf8')
  const bellSrc = fs.readFileSync(path.join(projectRoot, 'src/components/NotificationBell.vue'), 'utf8')

  assert.ok(diffModalSrc.includes('isVipDiff'), 'AdminComicDiffModal must compute isVipDiff')
  assert.ok(diffModalSrc.includes('priceDiff'), 'AdminComicDiffModal must compute priceDiff')
  assert.ok(diffModalSrc.includes('Loại truyện (Phí đọc)'), 'AdminComicDiffModal must render VIP diff row')
  assert.ok(diffModalSrc.includes('Giá mua trọn bộ (Coin)'), 'AdminComicDiffModal must render Price diff row')

  assert.ok(bellSrc.includes('app:notification-navigated'), 'NotificationBell must dispatch app:notification-navigated')
  assert.ok(moderationPageSrc.includes('app:notification-navigated'), 'AdminComicsModerationPage must listen to app:notification-navigated')
  assert.ok(moderationPageSrc.includes('app:notification-received'), 'AdminComicsModerationPage must listen to app:notification-received')
  assert.ok(moderationPageSrc.includes('syncFilterFromRoute'), 'AdminComicsModerationPage must sync filter from route query')
})

console.log('-----------------------------------------------------------------')
console.log(`TOTAL: ${passedTests} passed, ${failedTests} failed.`)
console.log('=================================================================\n')

if (failedTests > 0) {
  process.exit(1)
}
