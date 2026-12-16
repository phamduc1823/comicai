export type PostAssistantMode = 'write' | 'ideas'

export interface PostAssistantOption {
  value: string
  label: string
}

export interface PostAssistantStatus {
  ai_available: boolean
  free_limit: number
  free_remaining: number
  price: number
  balance: number
  next_reset_at: string
  max_topic_length: number
  styles: PostAssistantOption[]
  lengths: PostAssistantOption[]
}

export interface PostIdea {
  title: string
  description: string
}

export interface PostAssistantPayload {
  mode: PostAssistantMode
  topic: string
  style: string
  length?: string
  comic_id?: number
  client_request_id: string
}

export interface PostAssistantResult {
  mode: PostAssistantMode
  content?: string
  ideas?: PostIdea[]
  billing: { charged: number; used_free: boolean; balance: number }
  assistant: PostAssistantStatus
}
