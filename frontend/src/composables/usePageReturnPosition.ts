import { onUnmounted } from 'vue'

/** Vị trí đang xem: một bài viết làm mốc (nếu có) và vị trí cuộn dự phòng. */
export interface PagePosition {
  anchorId: number | null
  anchorTop: number | null
  scrollY: number
}

/** Thứ tự của trang hiện tại trong lịch sử trình duyệt (do Vue Router ghi). */
export function currentHistoryPosition(): number {
  return Number(window.history.state?.position ?? 0)
}

function postTop(postId: number): number | null {
  return document.getElementById(`post-${postId}`)?.getBoundingClientRect().top ?? null
}

/**
 * Ghi lại chỗ đang xem. Có clickedPostId thì lấy chính bài đó làm mốc,
 * không thì lấy bài đầu tiên đang nhìn thấy trên màn hình.
 */
export function capturePosition(postIds: number[], clickedPostId: number | null = null): PagePosition {
  const scrollY = window.scrollY || document.documentElement.scrollTop || 0
  const clickedTop = clickedPostId !== null ? postTop(clickedPostId) : null
  if (clickedTop !== null) return { anchorId: clickedPostId, anchorTop: clickedTop, scrollY }

  for (const id of postIds) {
    const rect = document.getElementById(`post-${id}`)?.getBoundingClientRect()
    if (rect && rect.bottom > 0 && rect.top < window.innerHeight) {
      return { anchorId: id, anchorTop: rect.top, scrollY }
    }
  }
  return { anchorId: null, anchorTop: null, scrollY }
}

/**
 * Trả trang về đúng vị trí đã ghi. Ảnh tải chậm làm nội dung bị đẩy đi, nên giữ vị trí
 * thêm vài giây và dừng ngay khi người dùng tự cuộn hoặc chạm.
 */
export function usePositionRestore() {
  let stopCurrent: (() => void) | null = null

  function restorePosition({ anchorId, anchorTop, scrollY }: PagePosition) {
    stopCurrent?.()

    function apply() {
      const currentTop = anchorId !== null ? postTop(anchorId) : null
      const top =
        currentTop !== null && Number.isFinite(anchorTop)
          ? window.scrollY + currentTop - Number(anchorTop)
          : scrollY
      window.scrollTo({ top, behavior: 'auto' })
    }

    // Tắt tính năng tự bù cuộn của trình duyệt trong lúc này, nếu không vị trí bị cộng hai lần khi ảnh tải xong
    const root = document.documentElement
    root.style.overflowAnchor = 'none'

    const observer = new ResizeObserver(apply)
    observer.observe(document.body)
    const timers = [60, 180].map((ms) => window.setTimeout(apply, ms))
    const userEvents = ['wheel', 'touchstart', 'pointerdown', 'keydown'] as const

    const stop = () => {
      observer.disconnect()
      root.style.overflowAnchor = ''
      timers.forEach((timer) => window.clearTimeout(timer))
      userEvents.forEach((name) => window.removeEventListener(name, stop))
      stopCurrent = null
    }
    timers.push(window.setTimeout(stop, 6000))
    userEvents.forEach((name) => window.addEventListener(name, stop, { passive: true }))
    stopCurrent = stop

    apply()
  }

  onUnmounted(() => stopCurrent?.())

  return { restorePosition }
}
