/**
 * Unit & Behavioral Verification for CAI-HOMEPAGE-VIP-SECTION-AND-COMIC-CARD-UI-02
 * Verifies:
 * 1. "Truyện VIP" section added as Section #2 on Homepage in exact order:
 *    Top truyện tuần -> Truyện VIP -> Truyện nổi bật -> Truyện mới cập nhật -> Truyện hoàn thành
 * 2. 5-comic limit across all homepage sections (dedupeAndLimit(..., 5), per_page: 5, grid 5-col)
 * 3. Container expansion on homepage discovery & search sections (1380px - 1540px)
 * 4. Comic cover aspect ratio (3:4) & uniform sizing
 * 5. Badges layout: .cover-top-right-badges flex column preventing Hot & Đã mua overlap
 * 6. Backend API VIP filter validation & query handling
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)
const projectRoot = path.resolve(__dirname, '..')

console.log('========================================================================')
console.log(' CAI-HOMEPAGE-VIP-SECTION-AND-COMIC-CARD-UI-02 VERIFICATION TESTS ')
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
// 1. Exact Section Order and "Truyện VIP" presence
// -------------------------------------------------------------------------
test('1. HomeDiscoverySections.vue contains "Truyện VIP" section in exact position 2', () => {
  const content = fs.readFileSync(path.join(projectRoot, 'src/components/HomeDiscoverySections.vue'), 'utf8')

  // Heading check
  assert.ok(content.includes('Truyện VIP'), 'Must have heading "Truyện VIP"')
  assert.ok(content.includes('section-vip-comics'), 'Must have section-vip-comics class')
  assert.ok(content.includes('vipComics'), 'Must have vipComics state')

  // Position check: Top truyện tuần < Truyện VIP < Truyện nổi bật < Truyện mới cập nhật < Truyện hoàn thành
  const posTop = content.indexOf('section-weekly-top')
  const posVip = content.indexOf('section-vip-comics')
  const posFeatured = content.indexOf('section-featured-comics')
  const posUpdated = content.indexOf('section-latest-updated')
  const posCompleted = content.indexOf('section-completed')

  assert.ok(posTop !== -1, 'Must find section-weekly-top')
  assert.ok(posVip !== -1, 'Must find section-vip-comics')
  assert.ok(posFeatured !== -1, 'Must find section-featured-comics')
  assert.ok(posUpdated !== -1, 'Must find section-latest-updated')
  assert.ok(posCompleted !== -1, 'Must find section-completed')

  assert.ok(posTop < posVip, 'Top truyện tuần must precede Truyện VIP')
  assert.ok(posVip < posFeatured, 'Truyện VIP must precede Truyện nổi bật')
  assert.ok(posFeatured < posUpdated, 'Truyện nổi bật must precede Truyện mới cập nhật')
  assert.ok(posUpdated < posCompleted, 'Truyện mới cập nhật must precede Truyện hoàn thành')
})

// -------------------------------------------------------------------------
// 2. VIP Query & Content Requirements
// -------------------------------------------------------------------------
test('2. VIP section queries is_vip: 1, filters price > 0, and handles empty state', () => {
  const content = fs.readFileSync(path.join(projectRoot, 'src/components/HomeDiscoverySections.vue'), 'utf8')

  assert.ok(
    content.includes("CatalogService.getComics({ is_vip: 1, per_page: 5 })"),
    'Must query CatalogService with { is_vip: 1, per_page: 5 }'
  )
  assert.ok(
    content.includes('c.price > 0') && content.includes('Boolean(c.is_vip)'),
    'Must filter out free comics and enforce price > 0'
  )
  assert.ok(
    content.includes('Hiện chưa có tác phẩm VIP nào.'),
    'Must have empty state for VIP section'
  )
  assert.ok(
    content.includes('to="/comics?vip=1"'),
    'Must link "Xem tất cả" to /comics?vip=1'
  )
})

// -------------------------------------------------------------------------
// 3. Maximum 5 comics per section & 5-column grids
// -------------------------------------------------------------------------
test('3. Limits all homepage discovery sections to maximum 5 items and 5 desktop columns', () => {
  const content = fs.readFileSync(path.join(projectRoot, 'src/components/HomeDiscoverySections.vue'), 'utf8')

  // dedupeAndLimit defaults to 5
  assert.ok(
    content.includes('function dedupeAndLimit(items: ComicListItem[], limit = 5)'),
    'dedupeAndLimit must default to limit = 5'
  )

  // All 5 queries use per_page: 5
  const matches = content.match(/per_page: 5/g)
  assert.ok(matches && matches.length >= 5, 'All 5 discovery section queries must specify per_page: 5')

  // None of the discovery queries should specify per_page: 6
  assert.ok(!content.includes('per_page: 6'), 'No query should request 6 items')

  // Grids on desktop (min-width: 1024px)
  assert.ok(
    content.includes('.featured-comics-grid') && content.includes('grid-template-columns: repeat(5, 1fr)'),
    '.featured-comics-grid must use repeat(5, 1fr) on desktop'
  )
  assert.ok(
    content.includes('.weekly-top-grid') && content.includes('grid-template-columns: repeat(5, 1fr)'),
    '.weekly-top-grid must use repeat(5, 1fr) on desktop'
  )
  assert.ok(
    content.includes('.comics-grid') && content.includes('grid-template-columns: repeat(5, 1fr)'),
    '.comics-grid must use repeat(5, 1fr) on desktop'
  )
})

// -------------------------------------------------------------------------
// 4. Expanded Container on Homepage (-20px each side: 1420px - 1580px)
// -------------------------------------------------------------------------
test('4. Expanded container on homepage (1420px - 1580px) without altering global 1200px container', () => {
  const discoveryContent = fs.readFileSync(path.join(projectRoot, 'src/components/HomeDiscoverySections.vue'), 'utf8')
  const searchContent = fs.readFileSync(path.join(projectRoot, 'src/components/HomeSearchSection.vue'), 'utf8')
  const globalTokens = fs.readFileSync(path.join(projectRoot, 'src/styles/tokens.css'), 'utf8')

  // Global tokens must preserve 1200px
  assert.ok(
    globalTokens.includes('--container-max-width: 1200px;'),
    'Global container token must remain 1200px'
  )

  // Discovery container must expand by 40px (20px left + 20px right)
  assert.ok(
    discoveryContent.includes('.discovery-container') && discoveryContent.includes('max-width: 1420px;'),
    '.discovery-container must expand to 1420px at 1024px'
  )
  assert.ok(
    discoveryContent.includes('max-width: 1580px;'),
    '.discovery-container must expand to 1580px at 1440px'
  )

  // Search catalog-body must expand by 40px (20px left + 20px right)
  assert.ok(
    searchContent.includes('.catalog-body') && searchContent.includes('max-width: 1420px;'),
    '.catalog-body must expand to 1420px at 1024px'
  )
  assert.ok(
    searchContent.includes('max-width: 1580px;'),
    '.catalog-body must expand to 1580px at 1440px'
  )
})

// -------------------------------------------------------------------------
// 5. ComicCard cover aspect ratio (3:4) & sizing
// -------------------------------------------------------------------------
test('5. ComicCard cover maintains strict 3:4 aspect ratio with uniform width', () => {
  const cardContent = fs.readFileSync(path.join(projectRoot, 'src/components/ComicCard.vue'), 'utf8')

  assert.ok(
    cardContent.includes('aspect-ratio: 3 / 4;'),
    'cover-wrapper must define aspect-ratio: 3 / 4'
  )
  assert.ok(
    cardContent.includes('object-fit: cover;'),
    'comic-cover must define object-fit: cover'
  )
})

// -------------------------------------------------------------------------
// 6. Badges layout: Hot & Đã mua / VIP separation in flex column
// -------------------------------------------------------------------------
test('6. ComicCard uses .cover-top-right-badges flex column placing Hot on top and Đã mua / VIP directly below', () => {
  const cardContent = fs.readFileSync(path.join(projectRoot, 'src/components/ComicCard.vue'), 'utf8')

  // Check wrapper existence
  assert.ok(
    cardContent.includes('<div class="cover-top-right-badges">'),
    'ComicCard must have <div class="cover-top-right-badges">'
  )

  // Check element ordering within container: Hot first, then Đã mua / VIP
  const posContainer = cardContent.indexOf('cover-top-right-badges')
  const posHot = cardContent.indexOf('badge-featured', posContainer)
  const posVip = cardContent.indexOf('badge-vip-tag', posContainer)

  assert.ok(posHot !== -1, 'badge-featured must be inside or right after top-right container')
  assert.ok(posVip !== -1, 'badge-vip-tag must be inside or right after top-right container')
  assert.ok(posHot < posVip, 'badge-featured (Hot) must appear before badge-vip-tag (Đã mua / VIP) in DOM')

  // Check CSS flex column rules
  assert.ok(
    cardContent.includes('.cover-top-right-badges {'),
    'Must define .cover-top-right-badges in CSS'
  )
  assert.ok(
    cardContent.includes('display: flex;') && cardContent.includes('flex-direction: column;') && cardContent.includes('gap: 4px;'),
    '.cover-top-right-badges must be flex-direction: column with gap: 4px to prevent overlapping'
  )
})

// -------------------------------------------------------------------------
// 7. Backend API: is_vip / vip filtering
// -------------------------------------------------------------------------
test('7. Backend supports is_vip & vip alias in ListComicsRequest and ComicController', () => {
  const requestContent = fs.readFileSync(path.resolve(projectRoot, '../backend/app/Http/Requests/ListComicsRequest.php'), 'utf8')
  const controllerContent = fs.readFileSync(path.resolve(projectRoot, '../backend/app/Http/Controllers/Api/ComicController.php'), 'utf8')

  assert.ok(
    requestContent.includes("'is_vip' => ['sometimes', 'boolean']") && requestContent.includes("'vip' => ['sometimes', 'boolean']"),
    'ListComicsRequest must validate is_vip and vip as booleans'
  )
  assert.ok(
    controllerContent.includes("isset($validated['is_vip'])") && controllerContent.includes("whereNotNull('price')->where('price', '>', 0)"),
    'ComicController must filter is_vip and enforce price > 0 for VIP comics'
  )
})

// -------------------------------------------------------------------------
// 8. "Xem tất cả" (ComicsPage.vue) synchronization: 5 columns & expanded container
// -------------------------------------------------------------------------
test('8. ComicsPage.vue ("Xem tất cả") synchronizes with homepage: 5-column grid & expanded container', () => {
  const comicsPageContent = fs.readFileSync(path.join(projectRoot, 'src/pages/ComicsPage.vue'), 'utf8')

  // Grid on desktop must be 5 columns (NOT 6 columns)
  assert.ok(
    comicsPageContent.includes('@media (min-width: 1024px)'),
    'ComicsPage.vue must have @media (min-width: 1024px)'
  )
  assert.ok(
    comicsPageContent.includes('grid-template-columns: repeat(5, 1fr);'),
    'ComicsPage.vue must use repeat(5, 1fr) on desktop'
  )
  assert.ok(
    !comicsPageContent.includes('repeat(6, 1fr)'),
    'ComicsPage.vue must not contain repeat(6, 1fr)'
  )

  // Container must expand to 1420px at 1024px and 1580px at 1440px
  assert.ok(
    comicsPageContent.includes('.catalog-body') && comicsPageContent.includes('max-width: 1420px;'),
    'ComicsPage.vue .catalog-body must expand to 1420px at 1024px'
  )
  assert.ok(
    comicsPageContent.includes('max-width: 1580px;'),
    'ComicsPage.vue .catalog-body must expand to 1580px at 1440px'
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
