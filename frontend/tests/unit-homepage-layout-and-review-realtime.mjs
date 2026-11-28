/**
 * Unit & Behavioral Verification for CAI-HOMEPAGE-ADMIN-REVIEW-REALTIME-01
 * Verifies:
 * 1. Homepage 5-column layout on desktop across HomeDiscoverySections.vue and HomeSearchSection.vue
 * 2. Responsive safety on mobile & tablet
 * 3. ComicCard cover-bottom-bar flex layout, avoiding coin & chapter collision
 * 4. ComicCard chaptersLabel formatting: exactly "0 chương" for 0/null/undefined
 * 5. Notification definitions & resubmission payload formatting for Comic and Chapter review
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)
const projectRoot = path.resolve(__dirname, '..')

console.log('========================================================================')
console.log(' CAI-HOMEPAGE-ADMIN-REVIEW-REALTIME-01 VERIFICATION TESTS ')
console.log('========================================================================\n')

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
// 1. HomeDiscoverySections.vue Desktop 5 Columns
// -------------------------------------------------------------------------
test('1. HomeDiscoverySections.vue limits desktop layout to 5 comics per row on desktop (>=1024px)', () => {
  const fileContent = fs.readFileSync(path.join(projectRoot, 'src/components/HomeDiscoverySections.vue'), 'utf8')

  assert.ok(
    fileContent.includes('@media (min-width: 1024px)'),
    'HomeDiscoverySections.vue must have @media (min-width: 1024px)'
  )
  assert.ok(
    fileContent.includes('.comics-grid') && fileContent.includes('grid-template-columns: repeat(5, 1fr)'),
    '.comics-grid must define repeat(5, 1fr) for desktop'
  )
  assert.ok(
    fileContent.includes('.weekly-top-grid') && fileContent.includes('grid-template-columns: repeat(5, 1fr)'),
    '.weekly-top-grid must define repeat(5, 1fr) for desktop'
  )
  // Ensure mobile/tablet responsive layouts exist
  assert.ok(
    fileContent.includes('grid-template-columns: repeat(2, 1fr)'),
    'Mobile layout should be preserved (repeat(2, 1fr))'
  )
  assert.ok(
    fileContent.includes('grid-template-columns: repeat(3, 1fr)') || fileContent.includes('grid-template-columns: repeat(4, 1fr)'),
    'Tablet layout should be preserved'
  )
})

// -------------------------------------------------------------------------
// 2. HomeSearchSection.vue Desktop 5 Columns
// -------------------------------------------------------------------------
test('2. HomeSearchSection.vue limits desktop layout to 5 comics per row on desktop (>=1024px)', () => {
  const fileContent = fs.readFileSync(path.join(projectRoot, 'src/components/HomeSearchSection.vue'), 'utf8')

  assert.ok(
    fileContent.includes('@media (min-width: 1024px)'),
    'HomeSearchSection.vue must have @media (min-width: 1024px)'
  )
  assert.ok(
    fileContent.includes('grid-template-columns: repeat(5, 1fr)'),
    'HomeSearchSection.vue must define repeat(5, 1fr) for desktop'
  )
})

// -------------------------------------------------------------------------
// 3. ComicCard.vue Layout & Collision Prevention
// -------------------------------------------------------------------------
test('3. ComicCard.vue uses .cover-bottom-bar flex container preventing badge overlap', () => {
  const fileContent = fs.readFileSync(path.join(projectRoot, 'src/components/ComicCard.vue'), 'utf8')

  assert.ok(
    fileContent.includes('<div class="cover-bottom-bar">'),
    'ComicCard must have <div class="cover-bottom-bar">'
  )
  assert.ok(
    fileContent.includes('.cover-bottom-bar {'),
    'ComicCard must define .cover-bottom-bar CSS rules'
  )
  assert.ok(
    fileContent.includes('display: flex;') && fileContent.includes('justify-content: space-between;') && fileContent.includes('gap: 6px;'),
    '.cover-bottom-bar must use flexbox with space-between and gap to prevent badge overlap'
  )
  assert.ok(
    fileContent.includes('max-width: 55%;') && fileContent.includes('text-overflow: ellipsis;'),
    'Badges inside .cover-bottom-bar must truncate gracefully on overflow'
  )
})

// -------------------------------------------------------------------------
// 4. ComicCard.vue Chapter Count Formatting (0 chương)
// -------------------------------------------------------------------------
test('4. ComicCard.vue formatting guarantees "0 chương" when count is 0 or nullish', () => {
  const fileContent = fs.readFileSync(path.join(projectRoot, 'src/components/ComicCard.vue'), 'utf8')

  // Check computed property implementation
  assert.ok(
    fileContent.includes('const chaptersLabel = computed('),
    'ComicCard must define chaptersLabel computed'
  )
  assert.ok(
    !fileContent.includes("'Chưa có chương'"),
    'ComicCard must NOT return "Chưa có chương"'
  )
  assert.ok(
    fileContent.includes('`${isNaN(count) ? 0 : count} chương`'),
    'ComicCard must format count as `${isNaN(count) ? 0 : count} chương`'
  )

  // Simulation test
  function computeChaptersLabel(props) {
    const raw = props.comic.published_chapters_count ?? props.comic.total_chapters ?? props.comic.chapters_count
    const count = Number(raw ?? 0)
    return `${isNaN(count) ? 0 : count} chương`
  }

  assert.equal(computeChaptersLabel({ comic: { published_chapters_count: 0 } }), '0 chương')
  assert.equal(computeChaptersLabel({ comic: { chapters_count: 0 } }), '0 chương')
  assert.equal(computeChaptersLabel({ comic: { published_chapters_count: null } }), '0 chương')
  assert.equal(computeChaptersLabel({ comic: { published_chapters_count: undefined } }), '0 chương')
  assert.equal(computeChaptersLabel({ comic: {} }), '0 chương')
  assert.equal(computeChaptersLabel({ comic: { published_chapters_count: 12 } }), '12 chương')
  assert.equal(computeChaptersLabel({ comic: { published_chapters_count: 1054 } }), '1054 chương')
})

// -------------------------------------------------------------------------
// 5. Backend Notification Service Whitelist & Realtime Setup
// -------------------------------------------------------------------------
test('5. NotificationService.php registers review notifications in BELL_NOTIFICATION_TYPES whitelist', () => {
  const backendServicePath = path.resolve(projectRoot, '../backend/app/Services/NotificationService.php')
  const fileContent = fs.readFileSync(backendServicePath, 'utf8')

  const expectedClasses = [
    'ComicSubmittedForReviewNotification::class',
    'ComicChangesSubmittedNotification::class',
    'ChapterSubmittedForReviewNotification::class',
    'CreatorApplicationSubmittedNotification::class',
    'ReportSubmittedNotification::class',
    'ErrorFeedbackSubmittedNotification::class',
  ]

  for (const c of expectedClasses) {
    assert.ok(
      fileContent.includes(c),
      `NotificationService.php BELL_NOTIFICATION_TYPES must include ${c}`
    )
  }

  assert.ok(
    fileContent.includes('function notifyAllActiveAdmins('),
    'NotificationService must implement notifyAllActiveAdmins'
  )
  assert.ok(
    fileContent.includes('function notifyComicSubmittedForReview('),
    'NotificationService must implement notifyComicSubmittedForReview'
  )
  assert.ok(
    fileContent.includes('function notifyChapterSubmittedForReview('),
    'NotificationService must implement notifyChapterSubmittedForReview'
  )
})

// -------------------------------------------------------------------------
// 6. Notification Payloads: Resubmission Flag & Destination URLs
// -------------------------------------------------------------------------
test('6. Comic & Chapter review notifications support $isResubmission flag with proper destination URLs', () => {
  const comicNotifPath = path.resolve(projectRoot, '../backend/app/Notifications/ComicSubmittedForReviewNotification.php')
  const chapterNotifPath = path.resolve(projectRoot, '../backend/app/Notifications/ChapterSubmittedForReviewNotification.php')

  const comicContent = fs.readFileSync(comicNotifPath, 'utf8')
  const chapterContent = fs.readFileSync(chapterNotifPath, 'utf8')

  // Comic notification
  assert.ok(
    comicContent.includes('$isResubmission = false'),
    'ComicSubmittedForReviewNotification constructor must accept $isResubmission'
  )
  assert.ok(
    comicContent.includes('Yêu cầu duyệt lại bộ truyện') && comicContent.includes('Yêu cầu kiểm duyệt truyện'),
    'ComicSubmittedForReviewNotification must distinguish resubmission vs new submission in title'
  )
  assert.ok(
    comicContent.includes('/admin/moderation/comics?type='),
    'ComicSubmittedForReviewNotification action_url must navigate to admin comic moderation'
  )

  // Chapter notification
  assert.ok(
    chapterContent.includes('$isResubmission = false'),
    'ChapterSubmittedForReviewNotification constructor must accept $isResubmission'
  )
  assert.ok(
    chapterContent.includes('Chương truyện gửi duyệt lại') && chapterContent.includes('Chương truyện mới cần duyệt'),
    'ChapterSubmittedForReviewNotification must distinguish resubmission vs new submission in title'
  )
  assert.ok(
    chapterContent.includes('/admin/moderation/chapters'),
    'ChapterSubmittedForReviewNotification action_url must navigate to admin chapter moderation'
  )
})

// -------------------------------------------------------------------------
// 7. Creator Controllers: Reset rejection_reason & pass $isResubmission
// -------------------------------------------------------------------------
test('7. CreatorComicController & CreatorChapterController reset rejection_reason and pass isResubmission', () => {
  const comicCtrlPath = path.resolve(projectRoot, '../backend/app/Http/Controllers/Api/CreatorComicController.php')
  const chapterCtrlPath = path.resolve(projectRoot, '../backend/app/Http/Controllers/Api/CreatorChapterController.php')

  const comicContent = fs.readFileSync(comicCtrlPath, 'utf8')
  const chapterContent = fs.readFileSync(chapterCtrlPath, 'utf8')

  assert.ok(
    comicContent.includes('rejection_reason = null'),
    'CreatorComicController must clear rejection_reason upon submission'
  )
  assert.ok(
    comicContent.includes('notifyComicSubmittedForReview(') && comicContent.includes('$isResubmission'),
    'CreatorComicController must forward isResubmission flag to NotificationService'
  )

  assert.ok(
    chapterContent.includes('rejection_reason = null'),
    'CreatorChapterController must clear rejection_reason upon submission'
  )
  assert.ok(
    chapterContent.includes('notifyChapterSubmittedForReview(') && chapterContent.includes('$isResubmission'),
    'CreatorChapterController must forward isResubmission flag to NotificationService'
  )
})

console.log(`\n========================================================================`)
console.log(` Total tests: ${passedTests + failedTests} | Passed: ${passedTests} | Failed: ${failedTests}`)
console.log(`========================================================================\n`)

if (failedTests > 0) {
  process.exit(1)
} else {
  process.exit(0)
}
