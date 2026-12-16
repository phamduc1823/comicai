import { ref } from 'vue'

/**
 * Menu trái của Trang quản trị và Kênh sáng tác trên màn hình rộng.
 * Mỗi trang tự dựng layout riêng nên trạng thái đóng/mở phải nằm ngoài component.
 */
const KEY = 'studio-sidebar-collapsed'
const isCollapsed = ref(typeof localStorage !== 'undefined' && localStorage.getItem(KEY) === '1')

export function useStudioSidebar() {
  function toggleCollapsed() {
    isCollapsed.value = !isCollapsed.value
    localStorage.setItem(KEY, isCollapsed.value ? '1' : '0')
  }
  return { isCollapsed, toggleCollapsed }
}
