import type { UserRole } from './auth'

export interface UserProfileStats {
  posts_count: number
  comics_count: number
  followers_count?: number
  following_count?: number
}

export interface UserProfile {
  id: number
  name: string
  role: UserRole
  avatar_path: string | null
  avatar_url: string | null
  created_at: string
  is_following?: boolean
  stats: UserProfileStats
}

export interface UserProfileResponse {
  data: UserProfile
}
