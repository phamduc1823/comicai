export interface ChatbotComicCard {
  id: number
  title: string
  slug: string
  cover_url: string | null
  author_name: string | null
  stat: string | null
}

export interface ChatbotLink {
  label: string
  to: string
}

export interface ChatbotMessage {
  id: number | string
  role: 'user' | 'assistant'
  content: string
  comics?: ChatbotComicCard[]
  link?: ChatbotLink | null
}

export interface ChatbotStatus {
  ai_available: boolean
  free_limit: number
  free_remaining: number
  price: number
  balance: number
  max_message_length: number
  next_reset_at: string
}

export interface ChatbotSendResult extends ChatbotStatus {
  outcome: 'answered' | 'replayed' | 'refused' | 'not_found' | 'out_of_scope' | 'no_data'
  charged: number
  notice?: string
  messages: ChatbotMessage[]
}

export interface ChatbotMenuGroup {
  key: string
  label: string
  items: { id: string; label: string }[]
}

export interface ChatbotSystemAnswer {
  id: string
  title: string
  answer: string
  comics: ChatbotComicCard[]
  link: ChatbotLink | null
}
