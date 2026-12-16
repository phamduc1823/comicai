import { computed, ref } from 'vue'
import { PostAssistantService } from '@/services/postAssistantService'
import { getErrorMessage } from '@/services/httpClient'
import { useWalletStore } from '@/stores/wallet'
import type {
  PostAssistantMode,
  PostAssistantPayload,
  PostAssistantStatus,
  PostIdea,
} from '@/types/postAssistant'

export const MAX_POST_LENGTH = 5000

/**
 * Survives closing the form: a request whose answer never arrived is retried with the same id,
 * so the server returns the stored draft instead of charging again.
 */
let unanswered: { key: string; id: string } | null = null

export function resetPostAssistantRetry() {
  unanswered = null
}

/** Put a draft into the composer without silently losing what is already there. */
export function mergeDraft(current: string, draft: string, how: 'replace' | 'append'): string {
  if (how === 'replace' || !current.trim()) return draft
  return `${current.trimEnd()}\n\n${draft}`
}

export function usePostAssistant() {
  const wallet = useWalletStore()

  const status = ref<PostAssistantStatus | null>(null)
  const loadError = ref<string | null>(null)
  const error = ref<string | null>(null)
  const isGenerating = ref(false)

  const mode = ref<PostAssistantMode>('write')
  const topic = ref('')
  const style = ref('natural')
  const length = ref('medium')
  const comicId = ref<number | null>(null)

  const draft = ref('')
  const ideas = ref<PostIdea[]>([])
  const lastCharge = ref<string | null>(null)

  const isFree = computed(() => (status.value?.free_remaining ?? 0) > 0)
  const canAfford = computed(() => isFree.value || (status.value?.balance ?? 0) >= (status.value?.price ?? 0))
  const costLabel = computed(() => {
    if (!status.value) return ''
    if (isFree.value) return 'Lượt này miễn phí (1 lượt mỗi ngày).'
    return `Lượt này tốn ${status.value.price} Coin · Số dư ${status.value.balance} Coin.`
  })
  const canGenerate = computed(
    () => !isGenerating.value && !!status.value?.ai_available && !!topic.value.trim() && canAfford.value
  )

  function applyStatus(next: PostAssistantStatus) {
    status.value = next
    if (wallet.wallet) wallet.wallet.balance = next.balance
  }

  async function load() {
    loadError.value = null
    try {
      applyStatus(await PostAssistantService.status())
    } catch (err) {
      loadError.value = getErrorMessage(err, 'Không tải được trợ lý viết bài.')
    }
  }

  async function generate() {
    if (!canGenerate.value) return

    const request: Omit<PostAssistantPayload, 'client_request_id'> = {
      mode: mode.value,
      topic: topic.value.trim(),
      style: style.value,
      ...(mode.value === 'write' ? { length: length.value } : {}),
      ...(comicId.value ? { comic_id: comicId.value } : {}),
    }
    const key = JSON.stringify(request)
    const id = unanswered?.key === key ? unanswered.id : `post-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`
    unanswered = { key, id }

    isGenerating.value = true
    error.value = null
    lastCharge.value = null
    try {
      const result = await PostAssistantService.generate({ ...request, client_request_id: id })
      unanswered = null
      applyStatus(result.assistant)
      draft.value = result.content ?? ''
      ideas.value = result.ideas ?? []
      const { charged, used_free } = result.billing
      lastCharge.value = charged > 0 ? `Đã trừ ${charged} Coin.` : used_free ? 'Đã dùng lượt miễn phí.' : null
    } catch (err) {
      const response = (err as { response?: { status?: number; data?: any } }).response
      // No answer, still running, or an unexplained server failure: keep the id for the next try,
      // because the request may already be paid and its draft stored.
      const code = response?.data?.error_code
      const unknown = !response || (!code && (response.status ?? 0) >= 500)
      if (!unknown && code !== 'REQUEST_IN_PROGRESS') unanswered = null
      const assistant = response?.data?.data?.assistant
      if (assistant) applyStatus(assistant)
      error.value = response
        ? getErrorMessage(err, 'AI chưa thể trả lời lúc này.')
        : 'Mất kết nối trước khi nhận kết quả. Bấm tạo lại để lấy kết quả, bạn không bị trừ hai lần.'
    } finally {
      isGenerating.value = false
    }
  }

  /** Turn a suggested idea into a `write` request. It is sent only when the user asks. */
  function useIdea(idea: PostIdea) {
    mode.value = 'write'
    topic.value = `${idea.title}: ${idea.description}`.slice(0, status.value?.max_topic_length ?? 500)
    ideas.value = []
    draft.value = ''
  }

  return {
    status,
    loadError,
    error,
    isGenerating,
    mode,
    topic,
    style,
    length,
    comicId,
    draft,
    ideas,
    lastCharge,
    isFree,
    canAfford,
    canGenerate,
    costLabel,
    load,
    generate,
    useIdea,
  }
}
