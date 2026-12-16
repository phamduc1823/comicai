import { createClientRequestId, httpClient } from './httpClient'
import type {
  Genre,
  Tag,
  Banner,
  ComicListItem,
  ComicDetail,
  ChapterSummary,
  ChapterReader,
  ListComicsParams,
  CollectionResponse,
  SingleResponse,
  PaginatedResponse,
} from '@/types/catalog'

export interface AiSearchParams {
  q: string
  mode?: 'normal' | 'ai'
  genre?: string | string[]
  genres?: string[]
  tag?: string | string[]
  tags?: string[]
  status?: string | string[]
  statuses?: string[]
  age_rating?: string
  limit?: number
  /** 1 = reuse my own analysis of the same question from the last minutes (no new turn). */
  reuse?: 1
}

export interface AiSearchStatus {
  ai_available: boolean
  free_limit: number
  free_remaining: number
  free_reset_hours: number
  price: number
  balance: number | null
}

export interface AiSearchMeta {
  total: number
  query: string
  limit: number
  mode?: string
  is_fallback?: boolean
  ai_used?: boolean
  fallback_notice?: string | null
  request_id?: string | null
  remaining_free_today?: number | null
  quota_exhausted?: boolean
  insufficient_coins?: boolean
  required_coins?: number | null
  charged?: number
}

export interface AiSearchResponse {
  data: ComicListItem[]
  meta: AiSearchMeta
}

export interface AiSearchRequestOptions {
  signal?: AbortSignal
  requestId?: string
  idempotencyKey?: string
  timeoutMs?: number
}

export class CatalogService {
  /**
   * Fetch all active genres ordered alphabetically.
   * GET /api/genres
   */
  static async getGenres(): Promise<CollectionResponse<Genre>> {
    const response = await httpClient.get<CollectionResponse<Genre>>('/genres')
    return response.data
  }

  /**
   * Fetch all tags ordered alphabetically.
   * GET /api/tags
   */
  static async getTags(): Promise<CollectionResponse<Tag>> {
    const response = await httpClient.get<CollectionResponse<Tag>>('/tags')
    return response.data
  }

  /**
   * Fetch tag autocomplete suggestions.
   * GET /api/tags/suggestions?q=...&exclude=...
   */
  static async getTagSuggestions(
    query: string,
    excludeIds?: number[]
  ): Promise<CollectionResponse<Tag>> {
    const params: Record<string, string> = { q: query }
    if (excludeIds && excludeIds.length > 0) {
      params.exclude = excludeIds.join(',')
    }
    const response = await httpClient.get<CollectionResponse<Tag>>('/tags/suggestions', {
      params,
    })
    return response.data
  }

  /**
   * Fetch all active banners of approved comics ordered by sort_order.
   * GET /api/banners
   */
  static async getBanners(): Promise<CollectionResponse<Banner>> {
    const response = await httpClient.get<CollectionResponse<Banner>>('/banners')
    return response.data
  }

  /**
   * Fetch paginated list of approved comics with optional filters, search and sorting.
   * GET /api/comics
   */
  static async getComics(params?: ListComicsParams): Promise<PaginatedResponse<ComicListItem>> {
    const response = await httpClient.get<PaginatedResponse<ComicListItem>>('/comics', {
      params,
    })
    return response.data
  }

  static async aiSearchStatus(): Promise<AiSearchStatus> {
    const response = await httpClient.get<{ data: AiSearchStatus }>('/ai-search/status')
    return response.data.data
  }

  /**
   * Search comics using AI search / Gemini query understanding or normal fallback.
   * GET /api/ai-search
   */
  static async aiSearch(
    params: AiSearchParams,
    options: AiSearchRequestOptions = {}
  ): Promise<AiSearchResponse> {
    const requestId = options.requestId || createClientRequestId()
    const headers: Record<string, string> = {
      'X-Request-Id': requestId,
    }
    if (options.idempotencyKey) {
      headers['X-Idempotency-Key'] = options.idempotencyKey
    }

    const response = await httpClient.get<AiSearchResponse>('/ai-search', {
      params,
      signal: options.signal,
      timeout: options.timeoutMs ?? 12000,
      headers,
    })
    return response.data
  }

  /**
   * Fetch full details of an approved comic by slug.
   * GET /api/comics/{slug}
   */
  static async getComicDetail(slug: string): Promise<SingleResponse<ComicDetail>> {
    const encodedSlug = encodeURIComponent(slug)
    const response = await httpClient.get<SingleResponse<ComicDetail>>(`/comics/${encodedSlug}`)
    return response.data
  }

  /**
   * Fetch published chapters of an approved comic by slug.
   * GET /api/comics/{slug}/chapters
   */
  static async getChapters(slug: string): Promise<CollectionResponse<ChapterSummary>> {
    const encodedSlug = encodeURIComponent(slug)
    const response = await httpClient.get<CollectionResponse<ChapterSummary>>(
      `/comics/${encodedSlug}/chapters`
    )
    return response.data
  }

  /**
   * Fetch reader view for a published chapter by comic slug and chapter number.
   * GET /api/comics/{slug}/chapters/{chapterNumber}
   */
  static async getChapterReader(
    slug: string,
    chapterNumber: string | number
  ): Promise<SingleResponse<ChapterReader>> {
    const encodedSlug = encodeURIComponent(slug)
    const encodedChapter = encodeURIComponent(String(chapterNumber))
    const response = await httpClient.get<SingleResponse<ChapterReader>>(
      `/comics/${encodedSlug}/chapters/${encodedChapter}`
    )
    return response.data
  }

  /**
   * Rate an approved comic (1 to 5 stars).
   * POST /api/comics/{slug}/rating
   */
  static async rateComic(
    comicIdOrSlug: number | string,
    rating: number
  ): Promise<{
    status: string
    message: string
    data: {
      comic_id: number
      rating_average: number | null
      ratings_count: number
      user_rating: number
    }
  }> {
    const encoded = encodeURIComponent(String(comicIdOrSlug))
    const response = await httpClient.post<{
      status: string
      message: string
      data: {
        comic_id: number
        rating_average: number | null
        ratings_count: number
        user_rating: number
      }
    }>(`/comics/${encoded}/rating`, { rating })
    return response.data
  }

  /**
   * Fetch rating summary and current user rating for a comic.
   * GET /api/comics/{slug}/rating
   */
  static async getComicRating(
    comicIdOrSlug: number | string
  ): Promise<{
    status: string
    data: {
      comic_id: number
      rating_average: number | null
      ratings_count: number
      user_rating: number | null
    }
  }> {
    const encoded = encodeURIComponent(String(comicIdOrSlug))
    const response = await httpClient.get<{
      status: string
      data: {
        comic_id: number
        rating_average: number | null
        ratings_count: number
        user_rating: number | null
      }
    }>(`/comics/${encoded}/rating`)
    return response.data
  }
}
