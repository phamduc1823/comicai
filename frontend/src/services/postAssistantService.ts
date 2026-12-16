import { httpClient } from './httpClient'
import type { PostAssistantPayload, PostAssistantResult, PostAssistantStatus } from '@/types/postAssistant'

interface Envelope<T> {
  status: 'success' | 'error'
  data: T
}

export const PostAssistantService = {
  async status(): Promise<PostAssistantStatus> {
    return (await httpClient.get<Envelope<PostAssistantStatus>>('/ai/post-assistant/status')).data.data
  },

  async generate(payload: PostAssistantPayload): Promise<PostAssistantResult> {
    const response = await httpClient.post<Envelope<PostAssistantResult>>('/ai/post-assistant/generate', payload, {
      timeout: 45000,
    })
    return response.data.data
  },
}
