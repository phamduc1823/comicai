import { createRouter, createWebHistory } from 'vue-router'
import HomePage from '@/pages/HomePage.vue'
import { useAuthStore } from '@/stores/auth'
import type { UserRole } from '@/types/auth'

declare module 'vue-router' {
  interface RouteMeta {
    title?: string
    requiresAuth?: boolean
    guestOnly?: boolean
    roles?: UserRole[]
  }
}

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  scrollBehavior(to, from, savedPosition) {
    // CAI-ADMIN-03: Strict protection for Admin UI and Admin Sidebar scroll state.
    // Preserves Admin layout and existing useAdminSidebarScroll composable behaviour.
    if (to.path.startsWith('/admin') || from.path.startsWith('/admin')) {
      return false
    }

    if (savedPosition) {
      return savedPosition
    }

    // Do not reset scroll if navigating directly to a target comment (handled smoothly by CommentSection)
    if (to.query.comment_id || (to.hash && to.hash.startsWith('#comment-'))) {
      return false
    }

    if (to.hash) {
      return { el: to.hash, behavior: 'smooth' }
    }

    // CAI-CATALOG-04: Preserve scroll position when staying on the same route path (e.g. filter/query param changes)
    if (to.path === from.path) {
      return false
    }

    // CAI-COMMUNITY-03: When navigating back to /community from a post detail, do not reset scroll to top
    if (to.path === '/community' && (from.path.startsWith('/posts/') || from.name === 'post-detail')) {
      if (savedPosition) {
        return savedPosition
      }
      return false
    }

    // Reset window scroll to top when opening a comic from home page or navigating between public pages
    if (
      to.name === 'comic-detail' ||
      to.name === 'comic-reader' ||
      to.path.startsWith('/comics')
    ) {
      return { top: 0, left: 0 }
    }

    return { top: 0, left: 0 }
  },
  routes: [
    {
      path: '/',
      name: 'home',
      component: HomePage,
      meta: {
        title: 'BlueToon — Nền tảng đọc truyện tranh trực tuyến',
      },
    },
    {
      path: '/terms',
      name: 'terms',
      component: () => import('@/pages/TermsPage.vue'),
      meta: {
        title: 'Điều khoản dịch vụ — BlueToon',
      },
    },
    {
      path: '/creator-policy',
      name: 'creator-policy',
      component: () => import('@/pages/CreatorPolicyPage.vue'),
      meta: {
        title: 'Quy định dành cho người đăng truyện — BlueToon',
      },
    },
    {
      path: '/comics',
      name: 'comics',
      component: () => import('@/pages/ComicsPage.vue'),
      meta: {
        title: 'Danh mục truyện — BlueToon',
      },
    },
    {
      path: '/comics/:slug',
      name: 'comic-detail',
      component: () => import('@/pages/ComicDetailPage.vue'),
      meta: {
        title: 'Chi tiết truyện — BlueToon',
      },
    },
    {
      path: '/comics/:slug/chapters/:chapterNumber',
      name: 'comic-reader',
      component: () => import('@/pages/ComicReaderPage.vue'),
      meta: {
        title: 'Đọc truyện — BlueToon',
      },
    },
    {
      path: '/comics/:slug/read/:chapterId',
      name: 'comic-reader-legacy',
      component: () => import('@/pages/ComicReaderLegacyRedirect.vue'),
      meta: {
        title: 'Đang mở chương truyện... — BlueToon',
      },
    },
    {
      path: '/community',
      name: 'community',
      component: () => import('@/views/CommunityPage.vue'),
      meta: {
        title: 'Cộng đồng — BlueToon',
      },
    },
    {
      path: '/posts/:id',
      name: 'post-detail',
      component: () => import('@/views/PostDetailPage.vue'),
      meta: {
        title: 'Chi tiết bài viết — BlueToon',
      },
    },
    {
      path: '/users/:id',
      name: 'user-profile',
      component: () => import('@/pages/UserProfilePage.vue'),
      meta: {
        title: 'Hồ sơ người dùng — BlueToon',
      },
    },
    {
      path: '/profile',
      name: 'account-profile',
      component: () => import('@/pages/AccountProfilePage.vue'),
      meta: {
        title: 'Quản lý tài khoản — BlueToon',
        requiresAuth: true,
      },
    },
    {
      path: '/account/users',
      alias: ['/users-connections', '/connections'],
      name: 'account-users',
      component: () => import('@/pages/UserConnectionsPage.vue'),
      meta: {
        title: 'Người dùng — BlueToon',
        requiresAuth: true,
      },
    },
    {
      path: '/account',
      redirect: '/profile',
    },
    {
      path: '/library',
      name: 'library',
      component: () => import('@/pages/LibraryPage.vue'),
      meta: {
        title: 'Tủ sách của tôi — BlueToon',
        requiresAuth: true,
      },
    },
    {
      path: '/chat',
      name: 'chat',
      component: () => import('@/pages/ChatPage.vue'),
      meta: {
        title: 'Trò chuyện — BlueToon',
        requiresAuth: true,
      },
    },
    {
      path: '/wallet',
      name: 'wallet',
      component: () => import('@/pages/WalletPage.vue'),
      meta: {
        title: 'Ví Coin của tôi — BlueToon',
        requiresAuth: true,
      },
    },
    {
      path: '/become-creator',
      name: 'creator-application',
      component: () => import('@/pages/CreatorApplicationPage.vue'),
      meta: {
        title: 'Đăng ký Tác giả — BlueToon',
      },
    },
    {
      path: '/creator-application',
      redirect: '/become-creator',
    },
    {
      path: '/login',
      name: 'login',
      component: () => import('@/pages/LoginPage.vue'),
      meta: {
        title: 'Đăng nhập — BlueToon',
        guestOnly: true,
      },
    },
    {
      path: '/register',
      name: 'register',
      component: () => import('@/pages/RegisterPage.vue'),
      meta: {
        title: 'Đăng ký — BlueToon',
        guestOnly: true,
      },
    },
    {
      path: '/creator',
      redirect: '/creator/comics',
    },
    {
      path: '/creator/comics',
      name: 'creator-comics',
      component: () => import('@/pages/creator/CreatorComicsPage.vue'),
      meta: {
        title: 'Truyện của tôi — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator', 'admin'],
      },
    },
    {
      path: '/creator/comics/create',
      name: 'creator-comic-create',
      component: () => import('@/pages/creator/CreatorComicFormPage.vue'),
      meta: {
        title: 'Đăng truyện mới — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator', 'admin'],
      },
    },
    {
      path: '/creator/comics/:id/edit',
      name: 'creator-comic-edit',
      component: () => import('@/pages/creator/CreatorComicFormPage.vue'),
      meta: {
        title: 'Chỉnh sửa truyện — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator', 'admin'],
      },
    },
    {
      path: '/creator/comics/:comicId/chapters',
      name: 'creator-comic-chapters',
      component: () => import('@/pages/creator/CreatorChaptersPage.vue'),
      meta: {
        title: 'Quản lý chương — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator', 'admin'],
      },
    },
    {
      path: '/creator/chapters/:id/images',
      name: 'creator-chapter-images',
      component: () => import('@/pages/creator/CreatorChapterImagesPage.vue'),
      meta: {
        title: 'Quản lý ảnh chương — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator', 'admin'],
      },
    },
    {
      path: '/creator/earnings',
      name: 'creator-earnings',
      component: () => import('@/pages/creator/CreatorEarningsPage.vue'),
      meta: {
        title: 'Doanh thu & Thu nhập — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator', 'admin'],
      },
    },
    {
      path: '/creator/withdrawals',
      name: 'creator-withdrawals',
      component: () => import('@/pages/creator/CreatorWithdrawalPage.vue'),
      meta: {
        title: 'Rút tiền tác giả — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator'],
      },
    },
    {
      path: '/creator/withdrawals/:id',
      name: 'creator-withdrawal-detail',
      component: () => import('@/pages/creator/CreatorWithdrawalPage.vue'),
      meta: {
        title: 'Chi tiết yêu cầu rút tiền — Kênh sáng tác BlueToon',
        requiresAuth: true,
        roles: ['creator'],
      },
    },
    {
      path: '/creator/comics/:id',
      redirect: (to) => `/comics/${to.params.id}`,
    },
    {
      path: '/admin',
      redirect: '/admin/dashboard',
    },
    {
      path: '/admin/dashboard',
      name: 'admin-dashboard',
      component: () => import('@/pages/admin/AdminDashboardPage.vue'),
      meta: {
        title: 'Thống kê tổng quát — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/users',
      name: 'admin-users',
      component: () => import('@/pages/admin/AdminUsersPage.vue'),
      meta: {
        title: 'Quản lý Người dùng — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/comics',
      name: 'admin-comics',
      component: () => import('@/pages/admin/AdminComicsCatalogPage.vue'),
      meta: {
        title: 'Quản lý Truyện — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/comics/:comicId',
      name: 'admin-comic-detail',
      component: () => import('@/pages/admin/AdminComicDetailPage.vue'),
      props: true,
      meta: {
        title: 'Chi tiết truyện & Quản lý chương — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/comics/:comicId/chapters',
      name: 'admin-comic-chapters',
      component: () => import('@/pages/admin/AdminComicDetailPage.vue'),
      props: (route) => ({ comicId: route.params.comicId, defaultTab: 'chapters' }),
      meta: {
        title: 'Quản lý chương — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/comics/:comicId/chapters/:chapterId',
      name: 'admin-comic-chapter-detail',
      component: () => import('@/pages/admin/AdminComicDetailPage.vue'),
      props: (route) => ({ comicId: route.params.comicId, chapterId: route.params.chapterId, defaultTab: 'chapters' }),
      meta: {
        title: 'Chi tiết chương — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/chapters',
      name: 'admin-chapters-catalog',
      component: () => import('@/pages/admin/AdminChaptersCatalogPage.vue'),
      meta: {
        title: 'Kho Chương — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/genres-tags',
      name: 'admin-genres-tags',
      component: () => import('@/pages/admin/AdminGenresTagsPage.vue'),
      meta: {
        title: 'Quản lý Thể loại & Thẻ — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/wallets',
      name: 'admin-wallets-ledger',
      component: () => import('@/pages/admin/AdminWalletTransactionsPage.vue'),
      meta: {
        title: 'Sổ Cái & Ví Coin — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/vip-purchases',
      name: 'admin-vip-purchases',
      component: () => import('@/pages/admin/AdminVipPurchasesPage.vue'),
      meta: {
        title: 'Mua VIP & Hoàn Tiền — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/coin-orders',
      alias: ['/admin/coin-payment-orders', '/admin/payment-orders'],
      name: 'admin-coin-orders',
      component: () => import('@/pages/admin/AdminCoinPaymentOrdersPage.vue'),
      meta: {
        title: 'Đơn nạp Coin — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/withdrawals',
      name: 'admin-withdrawals',
      component: () => import('@/pages/admin/AdminWithdrawalsPage.vue'),
      meta: {
        title: 'Quản lý Rút tiền người sáng tác — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/withdrawals/:id',
      name: 'admin-withdrawal-detail',
      component: () => import('@/pages/admin/AdminWithdrawalsPage.vue'),
      meta: {
        title: 'Chi tiết Yêu cầu Rút tiền — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/settings/payment',
      name: 'admin-settings-payment',
      component: () => import('@/pages/admin/AdminPaymentSettingsPage.vue'),
      meta: {
        title: 'Cài đặt Thanh toán — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/settings/ai',
      name: 'admin-settings-ai',
      component: () => import('@/pages/admin/AdminAiSettingsPage.vue'),
      meta: {
        title: 'Quản lý AI — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/broadcast-notifications',
      name: 'admin-broadcast-notifications',
      component: () => import('@/pages/admin/AdminBroadcastNotificationsPage.vue'),
      meta: {
        title: 'Thông Báo Hệ Thống — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/moderation',
      redirect: '/admin/moderation/comics',
    },
    {
      path: '/admin/moderation/comics',
      name: 'admin-moderation-comics',
      component: () => import('@/pages/admin/AdminComicsModerationPage.vue'),
      meta: {
        title: 'Duyệt truyện — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/moderation/chapters',
      name: 'admin-moderation-chapters',
      component: () => import('@/pages/admin/AdminChaptersModerationPage.vue'),
      meta: {
        title: 'Duyệt chương — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/banners',
      name: 'admin-banners',
      component: () => import('@/pages/admin/AdminBannersPage.vue'),
      meta: {
        title: 'Quản lý Ảnh quảng bá — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/reports',
      name: 'admin-reports',
      component: () => import('@/pages/admin/AdminReportsPage.vue'),
      meta: {
        title: 'Quản lý Báo cáo vi phạm — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/creator-applications',
      name: 'admin-creator-applications',
      component: () => import('@/pages/admin/AdminCreatorApplicationsPage.vue'),
      meta: {
        title: 'Quản lý Hồ sơ người sáng tác — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/creator-applications/:id',
      name: 'admin-creator-application-detail',
      component: () => import('@/pages/admin/AdminCreatorApplicationDetailPage.vue'),
      meta: {
        title: 'Chi tiết Hồ sơ người sáng tác — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/creator-policy',
      name: 'admin-creator-policy',
      component: () => import('@/pages/admin/AdminCreatorPolicyPage.vue'),
      meta: {
        title: 'Quy định người đăng truyện — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/creators',
      name: 'admin-creators',
      component: () => import('@/pages/admin/AdminCreatorsPage.vue'),
      meta: {
        title: 'Quản lý người sáng tác — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/admin/creators/:id',
      name: 'admin-creator-detail',
      component: () => import('@/pages/admin/AdminCreatorDetailPage.vue'),
      meta: {
        title: 'Chi tiết người sáng tác — Quản trị BlueToon',
        requiresAuth: true,
        roles: ['admin'],
      },
    },
    {
      path: '/error',
      name: 'error',
      component: () => import('@/pages/ErrorPage.vue'),
      meta: {
        title: 'Thông báo lỗi — BlueToon',
      },
    },
    {
      path: '/:pathMatch(.*)*',
      name: 'not-found',
      component: () => import('@/pages/ErrorPage.vue'),
      meta: {
        title: '404 - Không tìm thấy trang — BlueToon',
      },
      props: { defaultCode: '404' },
    },
  ],
})

/**
 * Validate that a redirect target is a safe internal route and does not cause a redirect loop.
 */
export function getSafeGuestRedirect(target: unknown, currentPath: string, currentFullPath: string): string | null {
  if (typeof target !== 'string' || !target.startsWith('/') || target.startsWith('//')) {
    return null
  }

  // Extract pathname part without query string or hash fragment
  const targetPath = target.split('?')[0].split('#')[0]

  // Reject if redirect target matches current route path or fullPath
  if (targetPath === currentPath || target === currentFullPath) {
    return null
  }

  // Inspect resolved route destination through router
  try {
    const resolved = router.resolve(target)
    // Reject if destination route is also guestOnly (prevents redirect chains/loops)
    if (resolved.meta?.guestOnly) {
      return null
    }
    // Reject if resolved path matches current route
    if (resolved.path === currentPath) {
      return null
    }
    return target
  } catch {
    return null
  }
}

router.beforeEach(async (to) => {
  // Update document title if specified
  if (to.meta.title && typeof to.meta.title === 'string') {
    document.title = to.meta.title
  }

  const authStore = useAuthStore()

  // Ensure authentication state has been initialized before evaluating route access
  if (!authStore.isInitialized) {
    await authStore.initialize()
  }

  // Handle routes requiring authentication
  if (to.meta.requiresAuth) {
    if (!authStore.isAuthenticated) {
      // If verification failed due to network or server error
      if (authStore.sessionStatus === 'error') {
        if (to.path === '/') return true
        return {
          path: '/',
          query: {
            auth_error: 'network',
            redirect: to.fullPath !== '/' ? to.fullPath : undefined,
          },
        }
      }

      // Check if login route exists (Step 4.4 will create it)
      if (router.hasRoute('login')) {
        return {
          name: 'login',
          query: { redirect: to.fullPath !== '/' ? to.fullPath : undefined },
        }
      }

      // If login route does not exist yet, safely redirect to home preserving redirect query
      if (to.path === '/') return true
      return {
        path: '/',
        query: { redirect: to.fullPath !== '/' ? to.fullPath : undefined },
      }
    }

    // Authenticated: check required roles if specified
    if (to.meta.roles && to.meta.roles.length > 0) {
      const userRole = authStore.userRole
      if (!userRole || !to.meta.roles.includes(userRole)) {
        return {
          path: '/error',
          query: {
            code: '403',
            from: to.fullPath,
          },
        }
      }
    }
  }

  // Handle guest-only routes (e.g. login / register)
  if (to.meta.guestOnly && authStore.isAuthenticated) {
    const safeRedirect = getSafeGuestRedirect(to.query.redirect, to.path, to.fullPath)
    if (safeRedirect) {
      return safeRedirect
    }
    if (to.path === '/') return true
    return { path: '/' }
  }

  return true
})

export default router
