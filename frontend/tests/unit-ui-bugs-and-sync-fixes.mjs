import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

function read(relPath) {
  return fs.readFileSync(path.resolve(relPath), 'utf-8')
}

test('1. ComicsPage & HomeSearchSection use per_page: 20 matching 5-column desktop grid', () => {
  const comicsPage = read('frontend/src/pages/ComicsPage.vue')
  const homeSearch = read('frontend/src/components/HomeSearchSection.vue')

  assert.ok(comicsPage.includes('per_page: 20'), 'ComicsPage must request per_page: 20')
  assert.ok(comicsPage.includes('limit: 20'), 'ComicsPage AI search must request limit: 20')
  assert.ok(!comicsPage.includes('per_page: 18'), 'ComicsPage must not use mismatched per_page: 18')

  assert.ok(homeSearch.includes('per_page: 20'), 'HomeSearchSection must request per_page: 20')
  assert.ok(homeSearch.includes('limit: 20'), 'HomeSearchSection AI search must request limit: 20')
  assert.ok(!homeSearch.includes('per_page: 18'), 'HomeSearchSection must not use mismatched per_page: 18')
})

test('2. Admin & Creator management list endpoints default to DESC (newest on top)', () => {
  const comicMod = read('backend/app/Http/Controllers/Api/AdminComicModerationController.php')
  const chapterMod = read('backend/app/Http/Controllers/Api/AdminChapterModerationController.php')
  const creatorApp = read('backend/app/Http/Controllers/Api/AdminCreatorApplicationController.php')
  const genreCtrl = read('backend/app/Http/Controllers/Api/AdminGenreController.php')
  const tagCtrl = read('backend/app/Http/Controllers/Api/AdminTagController.php')
  const bannerCtrl = read('backend/app/Http/Controllers/Api/AdminBannerController.php')
  const adminChapCtrl = read('backend/app/Http/Controllers/Api/AdminChapterCatalogController.php')
  const creatorChapCtrl = read('backend/app/Http/Controllers/Api/CreatorChapterController.php')
  const adminComicDetail = read('frontend/src/pages/admin/AdminComicDetailPage.vue')

  assert.ok(comicMod.includes("orderBy('updated_at', 'desc')->orderBy('id', 'desc')"))
  assert.ok(chapterMod.includes("orderBy('created_at', 'desc')->orderBy('id', 'desc')"))
  assert.ok(creatorApp.includes("orderBy('created_at', 'desc')->orderBy('id', 'desc')"))
  assert.ok(!creatorApp.includes("orderBy('created_at', 'asc')"))
  assert.ok(genreCtrl.includes("input('sort_by', 'id')") && genreCtrl.includes("input('sort_dir', 'desc')"))
  assert.ok(tagCtrl.includes("input('sort_by', 'id')") && tagCtrl.includes("input('sort_dir', 'desc')"))
  assert.ok(bannerCtrl.includes("orderBy('created_at', 'desc')") && bannerCtrl.includes("orderBy('id', 'desc')"))
  assert.ok(adminChapCtrl.includes("orderBy('chapter_number', 'desc')->orderBy('id', 'desc')"))
  assert.ok(creatorChapCtrl.includes("orderBy('chapter_number', 'desc')") && creatorChapCtrl.includes("orderBy('id', 'desc')"))
  assert.ok(adminComicDetail.includes("('chapter_desc')"))
})

test('3. AdminLayout removes duplicate NotificationBell from admin-topbar while keeping realtime listener', () => {
  const adminLayout = read('frontend/src/layouts/AdminLayout.vue')
  assert.ok(!adminLayout.includes('<NotificationBell />'), 'AdminLayout must not render duplicate NotificationBell in admin-topbar')
  assert.ok(!adminLayout.includes("import NotificationBell"), 'AdminLayout must not have unused NotificationBell import')
  assert.ok(adminLayout.includes('useNotificationRealtime'), 'AdminLayout must keep useNotificationRealtime active')
})

test('4. CreatorComicsPage syncs comic review results in realtime and on reconnect/visibility', () => {
  const creatorComics = read('frontend/src/pages/creator/CreatorComicsPage.vue')
  const notifRealtime = read('frontend/src/composables/useNotificationRealtime.ts')

  assert.ok(creatorComics.includes('comic_review_result'), 'CreatorComicsPage must react to comic_review_result')
  assert.ok(creatorComics.includes('comic_changes_review_result'), 'CreatorComicsPage must react to comic_changes_review_result')
  assert.ok(creatorComics.includes("window.addEventListener('app:notification-received'"))
  assert.ok(creatorComics.includes("window.removeEventListener('app:notification-received'"))
  assert.ok(creatorComics.includes('onEchoReconnect'))
  assert.ok(creatorComics.includes('visibilitychange'))
  assert.ok(notifRealtime.includes('dispatchNotificationReceivedOnce'), 'useNotificationRealtime must dispatch deduplicated events for both WS and polling')
})

test('5. AdminComicDiffModal & backend pending_changes compare alternative_titles and status with aligned labels', () => {
  const diffModal = read('frontend/src/components/admin/AdminComicDiffModal.vue')
  const detailModal = read('frontend/src/components/admin/AdminComicDetailModal.vue')
  const creatorCtrl = read('backend/app/Http/Controllers/Api/CreatorComicController.php')
  const adminModCtrl = read('backend/app/Http/Controllers/Api/AdminComicModerationController.php')

  assert.ok(diffModal.includes('alternativeTitlesDiff'), 'AdminComicDiffModal must compute alternativeTitlesDiff')
  assert.ok(diffModal.includes('Tên khác (nếu có)'), 'AdminComicDiffModal must display Tên khác (nếu có)')
  assert.ok(diffModal.includes('Tiến độ sáng tác'), 'AdminComicDiffModal must display Tiến độ sáng tác')
  assert.ok(diffModal.includes('Nhãn độ tuổi phù hợp'), 'AdminComicDiffModal must display Nhãn độ tuổi phù hợp')
  assert.ok(diffModal.includes('Tác giả / Bút danh'), 'AdminComicDiffModal must display Tác giả / Bút danh')
  assert.ok(diffModal.includes('formatStatusLabel') && diffModal.includes('formatAgeRatingLabel'))

  assert.ok(detailModal.includes('Tên khác (nếu có)') && detailModal.includes('Tiến độ sáng tác'))

  assert.ok(creatorCtrl.includes("'alternative_titles' =>"), 'CreatorComicController must queue alternative_titles in pending_changes')
  assert.ok(creatorCtrl.includes("'status' =>"), 'CreatorComicController must queue status in pending_changes')
  assert.ok(adminModCtrl.includes("array_key_exists('alternative_titles', \$changes)"))
  assert.ok(adminModCtrl.includes("isset(\$changes['status'])"))
})

test('6 & 7. CreatorEarningsPage resolves comic cover_url with fallback and hides reader ID', () => {
  const earningsPage = read('frontend/src/pages/creator/CreatorEarningsPage.vue')
  const earningsService = read('backend/app/Services/CreatorEarningsService.php')

  assert.ok(earningsService.includes("'cover_url' => \$this->resolveComicCoverUrl("))
  assert.ok(earningsPage.includes('resolveComicCoverUrl(item.comic)'))
  assert.ok(earningsPage.includes('comic-thumb-fallback'))
  assert.ok(!earningsPage.includes('item.reader.id'), 'VIP sales history UI must NOT display reader ID')
  assert.ok(earningsPage.includes('item.reader.name'), 'VIP sales history UI must still display reader name')
})

test('8. AccountProfilePage removes redundant Đang theo dõi tab', () => {
  const accountPage = read('frontend/src/pages/AccountProfilePage.vue')
  assert.ok(!accountPage.includes("activeTab === 'following'"), 'AccountProfilePage must not have following tab')
  assert.ok(!accountPage.includes('<span>Đang theo dõi</span>'), 'AccountProfilePage must not render Đang theo dõi tab label')
  assert.ok(accountPage.includes("router.replace('/account/users#following')"))
})
