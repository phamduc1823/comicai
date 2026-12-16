<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { FeedbackService } from '@/services/feedbackService'
import { getErrorMessage } from '@/services/httpClient'

interface Props {
  defaultCode?: string
}

const props = withDefaults(defineProps<Props>(), {
  defaultCode: '',
})

const route = useRoute()
const router = useRouter()

// Resolve active error code from query param, prop, or fallback to '404'
const errorCode = computed(() => {
  const queryCode = typeof route.query.code === 'string' ? route.query.code.trim() : ''
  if (queryCode) return queryCode
  if (props.defaultCode) return props.defaultCode
  return '404'
})

// Resolve target URL where the error occurred
const errorUrl = computed(() => {
  const fromQuery = typeof route.query.from === 'string' ? route.query.from.trim() : ''
  if (fromQuery) {
    if (typeof window !== 'undefined' && fromQuery.startsWith('/')) {
      return `${window.location.origin}${fromQuery}`
    }
    return fromQuery
  }
  if (typeof window !== 'undefined') {
    return window.location.href
  }
  return route.fullPath
})

// Resolve error reference code (generated for 500 server errors)
const errorReference = computed(() => {
  return typeof route.query.ref === 'string' ? route.query.ref.trim() : null
})

// Custom message passed via query, if any
const customMessage = computed(() => {
  return typeof route.query.message === 'string' ? route.query.message.trim() : null
})

// Content config based on error code
const errorContent = computed(() => {
  const code = errorCode.value.toLowerCase()

  if (code === '403') {
    return {
      codeDisplay: '403',
      badgeText: 'TRUY CẬP BỊ TỪ CHỐI',
      badgeClass: 'badge-warning',
      title: 'Bạn không có quyền truy cập',
      description: customMessage.value || 'Bạn không được phép truy cập nội dung hoặc khu vực này. Vui lòng kiểm tra lại tài khoản hoặc quyền hạn của bạn.',
      showRetry: false,
    }
  }

  if (code === '500') {
    return {
      codeDisplay: '500',
      badgeText: 'LỖI HỆ THỐNG',
      badgeClass: 'badge-danger',
      title: 'Hệ thống đang gặp sự cố',
      description: customMessage.value || 'Đã xảy ra lỗi trong quá trình xử lý hệ thống. Vui lòng thử lại sau hoặc gửi phản hồi kèm mã tham chiếu để chúng tôi kiểm tra.',
      showRetry: true,
    }
  }

  if (code === 'network' || code === 'offline' || code === 'timeout') {
    return {
      codeDisplay: 'MẤT KẾT NỐI',
      badgeText: 'LỖI ĐƯỜNG TRUYỀN',
      badgeClass: 'badge-info',
      title: 'Không thể kết nối đến máy chủ',
      description: customMessage.value || 'Không thể kết nối đến hệ thống ComicAI. Vui lòng kiểm tra lại đường truyền internet của bạn và thử lại.',
      showRetry: true,
    }
  }

  // Default: 404 Not Found
  return {
    codeDisplay: '404',
    badgeText: 'KHÔNG TÌM THẤY',
    badgeClass: 'badge-primary',
    title: 'Không tìm thấy trang',
    description: customMessage.value || 'Trang bạn đang tìm kiếm không tồn tại, đã bị gỡ bỏ hoặc đã được chuyển sang địa chỉ khác.',
    showRetry: false,
  }
})

// Copy error reference state
const isCopied = ref(false)
let copyTimeoutId: ReturnType<typeof setTimeout> | null = null

async function handleCopyReference() {
  if (!errorReference.value) return
  try {
    if (navigator?.clipboard?.writeText) {
      await navigator.clipboard.writeText(errorReference.value)
    } else {
      const textarea = document.createElement('textarea')
      textarea.value = errorReference.value
      textarea.style.position = 'fixed'
      textarea.style.opacity = '0'
      document.body.appendChild(textarea)
      textarea.select()
      document.execCommand('copy')
      document.body.removeChild(textarea)
    }
    isCopied.value = true
    if (copyTimeoutId) clearTimeout(copyTimeoutId)
    copyTimeoutId = setTimeout(() => {
      isCopied.value = false
    }, 2500)
  } catch {
    // Non-fatal if clipboard copy is blocked
  }
}

// Action buttons
function handleGoBack() {
  // If user arrived from an internal route, go back safely
  if (typeof window !== 'undefined' && window.history.length > 1) {
    router.back()
  } else {
    router.push('/')
  }
}

function handleGoHome() {
  router.push('/')
}

function handleRetry() {
  const fromPath = typeof route.query.from === 'string' ? route.query.from : null
  if (fromPath && fromPath.startsWith('/') && fromPath !== route.fullPath) {
    router.push(fromPath)
  } else {
    window.location.reload()
  }
}

// Feedback Modal State
const isFeedbackModalOpen = ref(false)
const feedbackDescription = ref('')
const isSubmittingFeedback = ref(false)
const feedbackSuccess = ref(false)
const feedbackError = ref<string | null>(null)
const reportTimeFormatted = ref('')

function openFeedbackModal() {
  feedbackSuccess.value = false
  feedbackError.value = null
  reportTimeFormatted.value = new Date().toLocaleString('vi-VN')
  isFeedbackModalOpen.value = true
}

function closeFeedbackModal() {
  if (isSubmittingFeedback.value) return
  isFeedbackModalOpen.value = false
}

async function handleSubmitFeedback() {
  if (feedbackDescription.value.trim().length < 3) {
    feedbackError.value = 'Vui lòng nhập mô tả sự cố ít nhất 3 ký tự.'
    return
  }

  isSubmittingFeedback.value = true
  feedbackError.value = null

  try {
    await FeedbackService.sendErrorFeedback({
      error_code: errorCode.value,
      url: errorUrl.value,
      description: feedbackDescription.value.trim(),
      error_reference: errorReference.value,
    })

    feedbackSuccess.value = true
    feedbackDescription.value = ''
  } catch (err: unknown) {
    // Keep user's entered description on failure so work is not lost
    feedbackError.value = getErrorMessage(err, 'Không thể gửi phản hồi. Vui lòng thử lại sau.')
  } finally {
    isSubmittingFeedback.value = false
  }
}

onMounted(() => {
  // Set document title according to error code
  document.title = `${errorContent.value.codeDisplay} - ${errorContent.value.title} | BlueToon`
})
</script>

<template>
  <div class="error-page-wrapper">
    <div class="container error-container">
      <!-- Error Card Box -->
      <div class="error-card" role="alert">
        <!-- Visual Badge and Graphic -->
        <div class="error-graphic-section">
          <!-- 404 Illustration -->
          <div v-if="errorContent.codeDisplay === '404'" class="icon-bubble bubble-primary" aria-hidden="true">
            <svg class="error-svg" viewBox="0 0 64 64" fill="none" stroke="currentColor">
              <circle cx="28" cy="28" r="20" stroke-width="4" stroke-linecap="round" />
              <line x1="42" y1="42" x2="58" y2="58" stroke-width="5" stroke-linecap="round" />
              <line x1="22" y1="28" x2="34" y2="28" stroke-width="3" stroke-linecap="round" />
              <circle cx="28" cy="22" r="2" fill="currentColor" />
            </svg>
          </div>

          <!-- 403 Illustration -->
          <div v-else-if="errorContent.codeDisplay === '403'" class="icon-bubble bubble-warning" aria-hidden="true">
            <svg class="error-svg" viewBox="0 0 64 64" fill="none" stroke="currentColor">
              <path d="M32 4L12 12V28C12 42 21 54 32 60C43 54 52 42 52 28V12L32 4Z" stroke-width="4" stroke-linejoin="round" />
              <circle cx="32" cy="28" r="6" stroke-width="3" />
              <path d="M32 34V42" stroke-width="4" stroke-linecap="round" />
            </svg>
          </div>

          <!-- 500 Illustration -->
          <div v-else-if="errorContent.codeDisplay === '500'" class="icon-bubble bubble-danger" aria-hidden="true">
            <svg class="error-svg" viewBox="0 0 64 64" fill="none" stroke="currentColor">
              <rect x="8" y="10" width="48" height="18" rx="4" stroke-width="4" />
              <rect x="8" y="36" width="48" height="18" rx="4" stroke-width="4" />
              <circle cx="16" cy="19" r="2" fill="currentColor" />
              <circle cx="24" cy="19" r="2" fill="currentColor" />
              <circle cx="16" cy="45" r="2" fill="currentColor" />
              <circle cx="24" cy="45" r="2" fill="currentColor" />
              <path d="M40 24L48 40" stroke-width="3" stroke-linecap="round" />
              <path d="M48 24L40 40" stroke-width="3" stroke-linecap="round" />
            </svg>
          </div>

          <!-- Network / Offline Illustration -->
          <div v-else class="icon-bubble bubble-info" aria-hidden="true">
            <svg class="error-svg" viewBox="0 0 64 64" fill="none" stroke="currentColor">
              <path d="M12 24C18 18 46 18 52 24" stroke-width="4" stroke-linecap="round" />
              <path d="M20 34C26 29 38 29 44 34" stroke-width="4" stroke-linecap="round" />
              <circle cx="32" cy="48" r="4" fill="currentColor" />
              <line x1="10" y1="54" x2="54" y2="10" stroke-width="4" stroke-linecap="round" />
            </svg>
          </div>

          <!-- Status Code Heading -->
          <div class="code-badge" :class="errorContent.badgeClass">
            {{ errorContent.badgeText }}
          </div>
          <h1 class="error-status-code">{{ errorContent.codeDisplay }}</h1>
        </div>

        <!-- Typography Info -->
        <h2 class="error-title">{{ errorContent.title }}</h2>
        <p class="error-desc">{{ errorContent.description }}</p>

        <!-- Error Reference Box (500) -->
        <div v-if="errorReference" class="error-ref-container">
          <div class="error-ref-box">
            <span class="ref-label">Mã tham chiếu:</span>
            <code class="ref-code">{{ errorReference }}</code>
            <button
              type="button"
              class="btn-copy-ref"
              :aria-label="'Sao chép mã tham chiếu ' + errorReference"
              @click="handleCopyReference"
            >
              <span v-if="isCopied" class="copy-feedback"><i class="fa-solid fa-check" aria-hidden="true"></i> Đã chép</span>
              <span v-else>Sao chép</span>
            </button>
          </div>
          <p class="ref-hint">
            Vui lòng cung cấp mã này khi gửi phản hồi để đội ngũ kỹ thuật xử lý nhanh nhất.
          </p>
        </div>

        <!-- Main Action Buttons Row -->
        <div class="error-actions">
          <button
            type="button"
            class="btn-action btn-back"
            aria-label="Quay lại trang trước"
            @click="handleGoBack"
          >
            <span class="btn-icon"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></span> Quay lại
          </button>

          <button
            type="button"
            class="btn-action btn-home"
            aria-label="Về trang chủ BlueToon"
            @click="handleGoHome"
          >
            <span class="btn-icon"><i class="fa-solid fa-house" aria-hidden="true"></i></span> Về trang chủ
          </button>

          <button
            v-if="errorContent.showRetry"
            type="button"
            class="btn-action btn-retry"
            aria-label="Thử lại thao tác trước"
            @click="handleRetry"
          >
            <span class="btn-icon"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i></span> Thử lại
          </button>

          <button
            type="button"
            class="btn-action btn-feedback"
            aria-label="Gửi phản hồi sự cố cho ban quản trị"
            @click="openFeedbackModal"
          >
            <span class="btn-icon"><i class="fa-solid fa-envelope" aria-hidden="true"></i></span> Báo lỗi
          </button>
        </div>
      </div>
    </div>

    <!-- Error Feedback Modal -->
    <div
      v-if="isFeedbackModalOpen"
      class="modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="feedback-dialog-title"
      @click.self="closeFeedbackModal"
    >
      <div class="modal-dialog">
        <!-- Modal Header -->
        <div class="modal-header">
          <div class="modal-title-group">
            <span class="modal-icon" aria-hidden="true"><i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i></span>
            <h3 id="feedback-dialog-title" class="modal-title">Gửi phản hồi sự cố</h3>
          </div>
          <button
            type="button"
            class="btn-close-modal"
            aria-label="Đóng cửa sổ phản hồi"
            :disabled="isSubmittingFeedback"
            @click="closeFeedbackModal"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </div>

        <!-- Success Alert State -->
        <div v-if="feedbackSuccess" class="modal-body success-state">
          <div class="success-icon" aria-hidden="true"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></div>
          <h4 class="success-title">Đã gửi phản hồi thành công!</h4>
          <p class="success-text">
            Cảm ơn bạn đã đóng góp giúp hệ thống ComicAI (BlueToon) ngày một hoàn thiện hơn. Đội ngũ kỹ thuật sẽ sớm kiểm tra và khắc phục sự cố này.
          </p>
          <div class="modal-actions-right">
            <button
              type="button"
              class="btn-action btn-home"
              @click="closeFeedbackModal"
            >
              Đóng
            </button>
          </div>
        </div>

        <!-- Form Input State -->
        <form v-else class="modal-body" @submit.prevent="handleSubmitFeedback">
          <!-- Error Alert Banner -->
          <div v-if="feedbackError" class="feedback-alert-error" role="alert">
            {{ feedbackError }}
          </div>

          <!-- Metadata Context Preview (Auto-filled) -->
          <div class="context-grid">
            <div class="context-item">
              <span class="context-k">Mã lỗi:</span>
              <span class="context-v tag-code">{{ errorCode }}</span>
            </div>
            <div class="context-item">
              <span class="context-k">Thời gian:</span>
              <span class="context-v">{{ reportTimeFormatted }}</span>
            </div>
            <div v-if="errorReference" class="context-item full-width">
              <span class="context-k">Mã tham chiếu:</span>
              <span class="context-v text-highlight">{{ errorReference }}</span>
            </div>
            <div class="context-item full-width">
              <span class="context-k">Địa chỉ gặp lỗi:</span>
              <span class="context-v url-wrap" :title="errorUrl">{{ errorUrl }}</span>
            </div>
          </div>

          <!-- Description Field -->
          <div class="form-group">
            <label for="feedback-desc-input" class="form-label">
              Mô tả chi tiết sự cố bạn gặp phải <span class="required-star">*</span>
            </label>
            <textarea
              id="feedback-desc-input"
              v-model="feedbackDescription"
              class="form-textarea"
              rows="4"
              placeholder="Vui lòng mô tả thao tác trước khi xảy ra lỗi (ví dụ: đang đọc chapter 3, bấm chuyển trang, tải ảnh...)"
              maxlength="2000"
              required
              :disabled="isSubmittingFeedback"
            ></textarea>
            <div class="char-counter">
              <span>{{ feedbackDescription.length }} / 2000 ký tự (tối thiểu 3)</span>
            </div>
          </div>

          <!-- Modal Actions Footer -->
          <div class="modal-footer">
            <button
              type="button"
              class="btn-action btn-cancel"
              :disabled="isSubmittingFeedback"
              @click="closeFeedbackModal"
            >
              Hủy
            </button>
            <button
              type="submit"
              class="btn-action btn-submit"
              :disabled="isSubmittingFeedback || feedbackDescription.trim().length < 3"
            >
              <span v-if="isSubmittingFeedback" class="spinner"></span>
              <span v-else>Gửi phản hồi</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<style scoped>
.error-page-wrapper {
  min-height: calc(100vh - 140px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-xl) var(--spacing-md);
  background: radial-gradient(circle at 50% 20%, rgba(56, 189, 248, 0.05) 0%, transparent 60%),
              var(--color-bg);
}

.error-container {
  display: flex;
  justify-content: center;
  width: 100%;
}

.error-card {
  width: 100%;
  max-width: 680px;
  background-color: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-xl, 16px);
  padding: var(--spacing-2xl) var(--spacing-xl);
  text-align: center;
  box-shadow: 0 10px 30px rgba(0, 0, 0, 0.4);
  transition: transform 0.2s ease, box-shadow 0.2s ease;
}

/* Graphic and Status Code */
.error-graphic-section {
  display: flex;
  flex-direction: column;
  align-items: center;
  margin-bottom: var(--spacing-lg);
}

.icon-bubble {
  width: 96px;
  height: 96px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-bottom: var(--spacing-md);
  position: relative;
  transition: transform 0.3s ease;
}

.icon-bubble:hover {
  transform: scale(1.05);
}

.bubble-primary {
  background: rgba(56, 189, 248, 0.12);
  color: var(--color-primary);
  border: 2px solid rgba(56, 189, 248, 0.3);
  box-shadow: 0 0 24px rgba(56, 189, 248, 0.2);
}

.bubble-warning {
  background: rgba(245, 158, 11, 0.12);
  color: var(--color-warning);
  border: 2px solid rgba(245, 158, 11, 0.3);
  box-shadow: 0 0 24px rgba(245, 158, 11, 0.2);
}

.bubble-danger {
  background: rgba(239, 68, 68, 0.12);
  color: var(--color-danger);
  border: 2px solid rgba(239, 68, 68, 0.3);
  box-shadow: 0 0 24px rgba(239, 68, 68, 0.2);
}

.bubble-info {
  background: rgba(6, 182, 212, 0.12);
  color: var(--color-info);
  border: 2px solid rgba(6, 182, 212, 0.3);
  box-shadow: 0 0 24px rgba(6, 182, 212, 0.2);
}

.error-svg {
  width: 48px;
  height: 48px;
}

.code-badge {
  font-size: var(--font-size-xs, 0.75rem);
  font-weight: var(--font-weight-bold, 700);
  letter-spacing: 0.1em;
  padding: 0.25rem 0.75rem;
  border-radius: 9999px;
  margin-bottom: var(--spacing-xs);
  text-transform: uppercase;
}

.badge-primary {
  background: rgba(56, 189, 248, 0.15);
  color: var(--color-primary);
}

.badge-warning {
  background: rgba(245, 158, 11, 0.15);
  color: var(--color-warning);
}

.badge-danger {
  background: rgba(239, 68, 68, 0.15);
  color: var(--color-danger);
}

.badge-info {
  background: rgba(6, 182, 212, 0.15);
  color: var(--color-info);
}

.error-status-code {
  font-size: clamp(3rem, 7vw, 4.5rem);
  font-weight: 800;
  line-height: 1;
  color: var(--color-text-primary);
  margin: 0;
  letter-spacing: -0.02em;
}

/* Titles and Description */
.error-title {
  font-size: clamp(1.25rem, 3vw, 1.75rem);
  font-weight: 700;
  color: var(--color-text-primary);
  margin: 0 0 var(--spacing-sm);
}

.error-desc {
  font-size: var(--font-size-base, 1rem);
  color: var(--color-text-secondary);
  line-height: var(--line-height-relaxed, 1.625);
  max-width: 520px;
  margin: 0 auto var(--spacing-xl);
}

/* Reference Code Box */
.error-ref-container {
  background: var(--color-bg-surface);
  border: 1px dashed var(--color-border-subtle);
  border-radius: var(--radius-md, 8px);
  padding: var(--spacing-md);
  margin-bottom: var(--spacing-xl);
  display: inline-block;
  max-width: 100%;
}

.error-ref-box {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.ref-label {
  font-size: var(--font-size-sm, 0.875rem);
  color: var(--color-text-muted);
}

.ref-code {
  font-family: var(--font-family-mono);
  font-size: var(--font-size-sm, 0.875rem);
  font-weight: 600;
  color: var(--color-primary);
  background: rgba(56, 189, 248, 0.1);
  padding: 0.2rem 0.5rem;
  border-radius: 4px;
}

.btn-copy-ref {
  background: transparent;
  border: 1px solid var(--color-border);
  color: var(--color-text-secondary);
  font-size: var(--font-size-xs, 0.75rem);
  padding: 0.25rem 0.6rem;
  border-radius: 4px;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-copy-ref:hover {
  background: var(--color-bg-elevated);
  color: var(--color-text-primary);
  border-color: var(--color-border-accent);
}

.copy-feedback {
  color: var(--color-success);
  font-weight: 600;
}

.ref-hint {
  font-size: var(--font-size-xs, 0.75rem);
  color: var(--color-text-muted);
  margin: var(--spacing-xs) 0 0;
}

/* Action Buttons */
.error-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
}

.btn-action {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  min-height: 44px;
  padding: 0.6rem 1.25rem;
  font-size: var(--font-size-sm, 0.875rem);
  font-weight: 600;
  border-radius: var(--radius-md, 8px);
  cursor: pointer;
  transition: all 0.2s ease;
  border: none;
}

.btn-back {
  background: var(--color-bg-surface);
  color: var(--color-text-secondary);
  border: 1px solid var(--color-border);
}

.btn-back:hover {
  background: var(--color-bg-elevated);
  color: var(--color-text-primary);
  border-color: var(--color-text-secondary);
}

.btn-home {
  background: var(--color-primary);
  color: var(--color-text-inverse);
}

.btn-home:hover {
  background: var(--color-primary-hover);
  box-shadow: 0 0 12px var(--color-primary-glow);
}

.btn-retry {
  background: rgba(56, 189, 248, 0.15);
  color: var(--color-primary);
  border: 1px solid rgba(56, 189, 248, 0.3);
}

.btn-retry:hover {
  background: rgba(56, 189, 248, 0.25);
}

.btn-feedback {
  background: transparent;
  color: var(--color-text-secondary);
  border: 1px dashed var(--color-border-subtle);
}

.btn-feedback:hover {
  background: var(--color-bg-elevated);
  color: var(--color-text-primary);
  border-color: var(--color-primary);
}

/* Modal Backdrop and Dialog */
.modal-backdrop {
  position: fixed;
  inset: 0;
  background-color: rgba(0, 0, 0, 0.75);
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--spacing-md);
  z-index: 1000;
}

.modal-dialog {
  width: 100%;
  max-width: 560px;
  background: var(--color-bg-card);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg, 12px);
  box-shadow: 0 20px 40px rgba(0, 0, 0, 0.6);
  overflow: hidden;
  animation: modalFadeIn 0.2s ease-out;
}

@keyframes modalFadeIn {
  from {
    opacity: 0;
    transform: scale(0.96) translateY(-8px);
  }
  to {
    opacity: 1;
    transform: scale(1) translateY(0);
  }
}

.modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--spacing-md) var(--spacing-lg);
  border-bottom: 1px solid var(--color-border);
  background: var(--color-bg-surface);
}

.modal-title-group {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.modal-title {
  font-size: var(--font-size-base, 1rem);
  font-weight: 700;
  color: var(--color-text-primary);
  margin: 0;
}

.btn-close-modal {
  background: transparent;
  border: none;
  color: var(--color-text-muted);
  font-size: 1.25rem;
  cursor: pointer;
  padding: 0.25rem;
  line-height: 1;
  transition: color 0.15s ease;
}

.btn-close-modal:hover {
  color: var(--color-text-primary);
}

.modal-body {
  padding: var(--spacing-lg);
  text-align: left;
}

/* Success View in Modal */
.success-state {
  text-align: center;
  padding: var(--spacing-xl) var(--spacing-lg);
}

.success-icon {
  font-size: 3rem;
  margin-bottom: var(--spacing-sm);
}

.success-title {
  font-size: 1.25rem;
  font-weight: 700;
  color: var(--color-text-primary);
  margin: 0 0 var(--spacing-xs);
}

.success-text {
  font-size: var(--font-size-sm, 0.875rem);
  color: var(--color-text-secondary);
  line-height: var(--line-height-relaxed);
  margin: 0 0 var(--spacing-lg);
}

/* Context Grid */
.context-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-xs) var(--spacing-md);
  background: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm, 6px);
  padding: var(--spacing-sm) var(--spacing-md);
  margin-bottom: var(--spacing-md);
}

.context-item {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: var(--font-size-xs, 0.75rem);
}

.context-item.full-width {
  grid-column: 1 / -1;
}

.context-k {
  color: var(--color-text-muted);
  flex-shrink: 0;
}

.context-v {
  color: var(--color-text-secondary);
  font-weight: 500;
}

.context-v.tag-code {
  color: var(--color-primary);
  font-weight: 700;
}

.context-v.text-highlight {
  color: var(--color-warning);
  font-family: var(--font-family-mono);
}

.context-v.url-wrap {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/* Form Controls */
.form-group {
  margin-bottom: var(--spacing-md);
}

.form-label {
  display: block;
  font-size: var(--font-size-sm, 0.875rem);
  font-weight: 600;
  color: var(--color-text-primary);
  margin-bottom: var(--spacing-xs);
}

.required-star {
  color: var(--color-danger);
}

.form-textarea {
  width: 100%;
  background: var(--color-bg-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm, 6px);
  padding: var(--spacing-sm);
  font-size: var(--font-size-sm, 0.875rem);
  color: var(--color-text-primary);
  resize: vertical;
  min-height: 90px;
  outline: none;
  transition: border-color 0.2s ease;
}

.form-textarea:focus {
  border-color: var(--color-primary);
  box-shadow: 0 0 0 2px var(--color-primary-soft);
}

.char-counter {
  text-align: right;
  font-size: var(--font-size-xs, 0.75rem);
  color: var(--color-text-muted);
  margin-top: 0.25rem;
}

.feedback-alert-error {
  background: rgba(239, 68, 68, 0.15);
  border: 1px solid var(--color-danger);
  color: #fca5a5;
  font-size: var(--font-size-sm, 0.875rem);
  padding: 0.6rem var(--spacing-md);
  border-radius: var(--radius-sm, 6px);
  margin-bottom: var(--spacing-md);
}

.modal-footer {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--spacing-sm);
  margin-top: var(--spacing-lg);
}

.btn-cancel {
  background: transparent;
  color: var(--color-text-secondary);
  border: 1px solid var(--color-border);
}

.btn-cancel:hover {
  background: var(--color-bg-surface);
  color: var(--color-text-primary);
}

.btn-submit {
  background: var(--color-primary);
  color: var(--color-text-inverse);
}

.btn-submit:hover:not(:disabled) {
  background: var(--color-primary-hover);
}

.btn-submit:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.spinner {
  width: 16px;
  height: 16px;
  border: 2px solid rgba(0, 0, 0, 0.2);
  border-top-color: #000000;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
  display: inline-block;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

@media (max-width: 640px) {
  .error-card {
    padding: var(--spacing-xl) var(--spacing-md);
  }

  .context-grid {
    grid-template-columns: 1fr;
  }

  .error-actions {
    flex-direction: column;
    width: 100%;
  }

  .btn-action {
    width: 100%;
  }
}
</style>
