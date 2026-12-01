import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

test('CAI-USER-02: AppHeader account dropdown menu optimization', () => {
  const headerPath = path.resolve('frontend/src/components/AppHeader.vue')
  const content = fs.readFileSync(headerPath, 'utf-8')

  // 1. Hồ sơ cá nhân must be present
  assert.ok(content.includes('Hồ sơ cá nhân'), 'Must keep Hồ sơ cá nhân in dropdown menu')
  assert.ok(content.includes('to="/profile"'), 'Hồ sơ cá nhân must link to /profile')

  // 2. Cập nhật thông tin must NOT be a separate item in dropdown menu
  assert.ok(
    !content.includes('to="/profile#settings"'),
    'Must remove Cập nhật thông tin from dropdown menu'
  )

  // 3. Đổi mật khẩu must NOT be a separate item in dropdown menu
  assert.ok(
    !content.includes('to="/profile#password"'),
    'Must remove Đổi mật khẩu from dropdown menu'
  )

  // 4. Kênh sáng tác must be preserved
  assert.ok(content.includes('Kênh sáng tác (Studio)'), 'Must preserve Kênh sáng tác')
  assert.ok(content.includes('Đăng ký trở thành Creator'), 'Must preserve Become Creator CTA')

  // 5. Trang quản trị must be preserved
  assert.ok(content.includes('to="/admin/moderation/comics"'), 'Must preserve Trang quản trị')

  // 6. Đăng xuất must be preserved at bottom
  assert.ok(content.includes('handleLogout'), 'Must preserve Đăng xuất action')
  assert.ok(content.includes('Đăng xuất'), 'Must preserve Đăng xuất label')
})

test('CAI-USER-02: AccountProfilePage delegates following management to /account/users and preserves profile/password', () => {
  const profilePath = path.resolve('frontend/src/pages/AccountProfilePage.vue')
  const content = fs.readFileSync(profilePath, 'utf-8')

  // 1. Tab definition excludes 'following' (moved to /account/users)
  assert.ok(
    content.includes("'profile' | 'password' | 'creator'"),
    'activeTab must contain profile, password, and creator tabs'
  )
  assert.ok(
    !content.includes("activeTab === 'following'"),
    'Must NOT render redundant Đang theo dõi tab inside AccountProfilePage'
  )

  // 2. Legacy #following hash redirects to /account/users#following
  assert.ok(
    content.includes("router.replace('/account/users#following')"),
    'Legacy #following hash should redirect to /account/users#following'
  )

  // 3. Preserves existing password and update profile functionality
  assert.ok(
    content.includes('handleUpdateProfile'),
    'Must preserve handleUpdateProfile functionality'
  )
  assert.ok(
    content.includes('handleUpdatePassword'),
    'Must preserve handleUpdatePassword functionality'
  )
})

test('CAI-USER-02: CommunityConnectionsSidebar has user search box and toggle follow', () => {
  const sidebarPath = path.resolve('frontend/src/components/community/CommunityConnectionsSidebar.vue')
  const content = fs.readFileSync(sidebarPath, 'utf-8')

  // 1. Search box exists in Suggested section
  assert.ok(
    content.includes('sidebar-search-box'),
    'Must have sidebar search box container'
  )
  assert.ok(
    content.includes('userSearchQuery'),
    'Must bind search query'
  )
  assert.ok(
    content.includes('handleUserSearchInput'),
    'Must have user search input handler'
  )
  assert.ok(
    content.includes('clearUserSearch'),
    'Must have clear search button/handler'
  )

  // 2. Search results toggle follow
  assert.ok(
    content.includes('handleToggleFollowSearchResult'),
    'Must support toggling follow on search results'
  )

  // 3. Preserves sections: Message requests, Suggested, Following
  assert.ok(
    content.includes('following-users-heading'),
    'Must preserve Đang theo dõi section'
  )
  assert.ok(
    content.includes('suggested-users-heading'),
    'Must preserve Gợi ý theo dõi section'
  )
})

test('CAI-USER-02: CommunityService has searchUsers method and routes configured', () => {
  const servicePath = path.resolve('frontend/src/services/communityService.ts')
  const serviceContent = fs.readFileSync(servicePath, 'utf-8')
  assert.ok(
    serviceContent.includes('searchUsers(query: string)'),
    'CommunityService must have searchUsers method'
  )

  const routesPath = path.resolve('backend/routes/api.php')
  const routesContent = fs.readFileSync(routesPath, 'utf-8')
  assert.ok(
    routesContent.includes('/community/users/search'),
    'API routes must register /community/users/search'
  )
})
