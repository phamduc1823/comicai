import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { Post, PostSortOption, PaginationMeta } from '@/types/community'

export const useCommunityFeedStore = defineStore('communityFeed', () => {
  const posts = ref<Post[]>([])
  const paginationMeta = ref<PaginationMeta | null>(null)
  const currentSort = ref<PostSortOption>('latest')
  const selectedComicId = ref<number | null>(null)
  const currentPage = ref(1)
  const savedScrollY = ref(0)
  // Bài làm mốc và khoảng cách từ mép trên màn hình tới bài đó lúc rời trang
  const savedAnchorId = ref<number | null>(null)
  const savedAnchorTop = ref<number | null>(null)
  // Thứ tự của trang Cộng đồng trong lịch sử trình duyệt, để biết người dùng có quay lại đúng trang đó không
  const savedHistoryPosition = ref<number | null>(null)
  // Khác null khi đang xem tab "Bài đăng của tôi" của người dùng này
  const mineUserId = ref<number | null>(null)
  const lastActivePostId = ref<number | null>(null)
  const hasSavedState = ref(false)

  function saveFeedState(state: {
    posts: Post[]
    paginationMeta: PaginationMeta | null
    currentSort: PostSortOption
    selectedComicId: number | null
    currentPage: number
    scrollY: number
    anchorId?: number | null
    anchorTop?: number | null
    historyPosition?: number | null
    mineUserId?: number | null
    lastActivePostId?: number | null
  }) {
    posts.value = [...state.posts]
    paginationMeta.value = state.paginationMeta ? { ...state.paginationMeta } : null
    currentSort.value = state.currentSort
    selectedComicId.value = state.selectedComicId
    currentPage.value = state.currentPage
    savedScrollY.value = state.scrollY
    savedAnchorId.value = state.anchorId ?? null
    savedAnchorTop.value = state.anchorTop ?? null
    savedHistoryPosition.value = state.historyPosition ?? null
    mineUserId.value = state.mineUserId ?? null
    if (state.lastActivePostId !== undefined) {
      lastActivePostId.value = state.lastActivePostId
    }
    hasSavedState.value = true
  }

  function setLastActivePostId(postId: number | null) {
    lastActivePostId.value = postId
  }

  function clearFeedState() {
    posts.value = []
    paginationMeta.value = null
    currentSort.value = 'latest'
    selectedComicId.value = null
    currentPage.value = 1
    savedScrollY.value = 0
    savedAnchorId.value = null
    savedAnchorTop.value = null
    savedHistoryPosition.value = null
    mineUserId.value = null
    lastActivePostId.value = null
    hasSavedState.value = false
  }

  return {
    posts,
    paginationMeta,
    currentSort,
    selectedComicId,
    currentPage,
    savedScrollY,
    savedAnchorId,
    savedAnchorTop,
    savedHistoryPosition,
    mineUserId,
    lastActivePostId,
    hasSavedState,
    saveFeedState,
    setLastActivePostId,
    clearFeedState,
  }
})
