import { httpClient } from './httpClient'
import type {
  ChatbotMenuGroup,
  ChatbotMessage,
  ChatbotSendResult,
  ChatbotStatus,
  ChatbotSystemAnswer,
} from '@/types/chatbot'

interface Envelope<T> {
  status: 'success' | 'error'
  data: T
}

export const ChatbotService = {
  async bootstrap(): Promise<ChatbotStatus> {
    return (await httpClient.get<Envelope<ChatbotStatus>>('/chatbot/bootstrap')).data.data
  },

  async menu(): Promise<ChatbotMenuGroup[]> {
    return (await httpClient.get<Envelope<{ groups: ChatbotMenuGroup[] }>>('/chatbot/system-assistant')).data.data.groups
  },

  async ask(questionId: string): Promise<ChatbotSystemAnswer> {
    const response = await httpClient.post<Envelope<ChatbotSystemAnswer>>('/chatbot/system-assistant/query', {
      question_id: questionId,
    })
    return response.data.data
  },

  async conversation(): Promise<ChatbotMessage[]> {
    return (await httpClient.get<Envelope<{ messages: ChatbotMessage[] }>>('/chatbot/conversation')).data.data.messages
  },

  async clearConversation(): Promise<void> {
    await httpClient.delete('/chatbot/conversation')
  },

  async send(message: string, clientRequestId: string): Promise<ChatbotSendResult> {
    const response = await httpClient.post<Envelope<ChatbotSendResult>>(
      '/chatbot/message',
      { message, client_request_id: clientRequestId },
      { timeout: 45000 }
    )
    return response.data.data
  },
}
