import type { AiSearchResponse } from '@/services/catalogService'

/**
 * AI search answers already received in this browser tab, so that going back to a search does not
 * call the AI again. Kept in sessionStorage: it survives a reload and is gone with the tab.
 */
const KEY = 'ai-search-results'
const MAX_ENTRIES = 10

type Entry = { id: string; response: AiSearchResponse }

function readAll(): Entry[] {
  try {
    const parsed = JSON.parse(sessionStorage.getItem(KEY) || '[]')
    return Array.isArray(parsed) ? parsed : []
  } catch {
    return []
  }
}

/** The owner keeps one account's results away from the next account in the same tab. */
export function readAiResult(owner: number | string, signature: string): AiSearchResponse | null {
  return readAll().find((entry) => entry.id === `${owner}|${signature}`)?.response ?? null
}

export function saveAiResult(owner: number | string, signature: string, response: AiSearchResponse): void {
  const id = `${owner}|${signature}`
  const entries = [{ id, response }, ...readAll().filter((entry) => entry.id !== id)]
  try {
    sessionStorage.setItem(KEY, JSON.stringify(entries.slice(0, MAX_ENTRIES)))
  } catch {
    // Storage full or blocked: the next visit simply searches again.
  }
}
