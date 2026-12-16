import { defineStore } from 'pinia'
import { ref } from 'vue'
import { ChatbotService } from '@/services/chatbotService'
import { createClientRequestId, getErrorMessage, isAxiosError } from '@/services/httpClient'
import { useWalletStore } from '@/stores/wallet'
import type { ChatbotMenuGroup, ChatbotMessage, ChatbotStatus } from '@/types/chatbot'

// Server faults carry a reference that the administrator can look up in the log.
function describeError(err: unknown, fallback: string): string {
  const message = getErrorMessage(err, fallback)
  const reference = isAxiosError<{ error_reference?: string }>(err) ? err.response?.data?.error_reference : undefined
  return reference ? `${message} (Mã tham chiếu: ${reference})` : message
}

export const useChatbotStore = defineStore('chatbot', () => {
  const isOpen = ref(false)
  const activeTab = ref<'system' | 'ai'>('system')

  const menu = ref<ChatbotMenuGroup[]>([])
  const systemMessages = ref<ChatbotMessage[]>([])
  const isAsking = ref(false)
  const systemError = ref<string | null>(null)

  const status = ref<ChatbotStatus | null>(null)
  const messages = ref<ChatbotMessage[]>([])
  const draft = ref('')
  const isLoading = ref(false)
  const isSending = ref(false)
  const chatError = ref<string | null>(null)
  const needsTopUp = ref(false)

  // Reused when the same text is retried, so the server never charges twice.
  let pending: { message: string; id: string } | null = null
  // Bumped on reset so responses belonging to a previous account are dropped.
  let session = 0
  let localId = 0
  const nextLocalId = () => `local-${++localId}`

  function syncStatus(next: ChatbotStatus) {
    status.value = next
    useWalletStore().updateBalance(next.balance)
  }

  async function loadMenu() {
    if (menu.value.length) return
    const current = session
    systemError.value = null
    try {
      const groups = await ChatbotService.menu()
      if (current === session) menu.value = groups
    } catch (err) {
      if (current === session) systemError.value = describeError(err, 'Không thể tải danh sách câu hỏi.')
    }
  }

  async function ask(questionId: string, label: string) {
    if (isAsking.value) return
    const current = session
    isAsking.value = true
    systemError.value = null
    systemMessages.value.push({ id: nextLocalId(), role: 'user', content: label })
    try {
      const answer = await ChatbotService.ask(questionId)
      if (current !== session) return
      systemMessages.value.push({
        id: nextLocalId(),
        role: 'assistant',
        content: answer.answer,
        comics: answer.comics,
        link: answer.link,
      })
    } catch (err) {
      if (current === session) systemError.value = describeError(err, 'Không thể lấy câu trả lời.')
    } finally {
      if (current === session) isAsking.value = false
    }
  }

  async function loadChat() {
    if (isLoading.value || isSending.value) return
    const current = session
    isLoading.value = true
    chatError.value = null
    try {
      const [next, history] = await Promise.all([ChatbotService.bootstrap(), ChatbotService.conversation()])
      if (current !== session) return
      syncStatus(next)
      messages.value = history
    } catch (err) {
      if (current === session) chatError.value = describeError(err, 'Không thể tải cuộc trò chuyện.')
    } finally {
      if (current === session) isLoading.value = false
    }
  }

  async function send() {
    const text = draft.value.trim()
    if (!text || isSending.value) return
    const current = session
    if (pending?.message !== text) pending = { message: text, id: createClientRequestId() }

    isSending.value = true
    chatError.value = null
    needsTopUp.value = false
    const placeholder: ChatbotMessage = { id: nextLocalId(), role: 'user', content: text }
    messages.value.push(placeholder)
    draft.value = ''
    const dropPlaceholder = () => {
      messages.value = messages.value.filter((m) => m.id !== placeholder.id)
    }

    try {
      const result = await ChatbotService.send(text, pending.id)
      if (current !== session) return
      pending = null
      syncStatus(result)
      if (result.messages.length) {
        dropPlaceholder()
        const known = new Set(messages.value.map((m) => m.id))
        messages.value.push(...result.messages.filter((m) => !known.has(m.id)))
      } else if (result.notice) {
        // Unbilled reply (refused / not found): shown here only, never stored.
        messages.value.push({ id: nextLocalId(), role: 'assistant', content: result.notice })
      }
    } catch (err) {
      if (current !== session) return
      dropPlaceholder()
      draft.value = text
      chatError.value = describeError(err, 'Không thể gửi tin nhắn. Vui lòng thử lại.')
      if (isAxiosError<{ data?: ChatbotStatus }>(err)) {
        needsTopUp.value = err.response?.status === 402
        const next = err.response?.data?.data
        if (next && typeof next.balance === 'number') syncStatus(next)
      }
    } finally {
      if (current === session) isSending.value = false
    }
  }

  async function clearChat() {
    const current = session
    try {
      await ChatbotService.clearConversation()
      if (current === session) messages.value = []
    } catch (err) {
      if (current === session) chatError.value = describeError(err, 'Không thể xoá cuộc trò chuyện.')
    }
  }

  function reset() {
    session++
    pending = null
    activeTab.value = 'system'
    menu.value = []
    systemMessages.value = []
    status.value = null
    messages.value = []
    draft.value = ''
    isAsking.value = isLoading.value = isSending.value = false
    systemError.value = chatError.value = null
    needsTopUp.value = false
  }

  return {
    isOpen,
    activeTab,
    menu,
    systemMessages,
    isAsking,
    systemError,
    status,
    messages,
    draft,
    isLoading,
    isSending,
    chatError,
    needsTopUp,
    loadMenu,
    ask,
    loadChat,
    send,
    clearChat,
    reset,
  }
})
