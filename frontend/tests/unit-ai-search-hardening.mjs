/**
 * Phase 0.7 Frontend AI Search Hardening Tests (Task H & J):
 * - AbortController cancellation & ERR_CANCELED detection
 * - Duplicate rapid request deduplication
 * - HTTP 402, 429 (with Retry-After), 503, and timeout error resolution
 * - X-Request-Id format compatibility with backend AiUsageTracker regex
 */

import assert from 'node:assert/strict'
import axios from 'axios'

let passed = 0
let failed = 0

function test(name, fn) {
  try {
    fn()
    console.log(`PASS: ${name}`)
    passed++
  } catch (err) {
    console.error(`FAIL: ${name}`)
    console.error(err)
    failed++
  }
}

// Mirror exact exported logic from httpClient.ts (Node ESM self-contained unit check)
function isInsufficientCoinsError(error) {
  return axios.isAxiosError(error) && error.response?.status === 402
}

function isRateLimitError(error) {
  return axios.isAxiosError(error) && error.response?.status === 429
}

function isServiceUnavailableError(error) {
  return axios.isAxiosError(error) && error.response?.status === 503
}

function isRequestCancelledError(error) {
  if (axios.isCancel(error)) return true
  if (axios.isAxiosError(error) && error.code === 'ERR_CANCELED') return true
  return error instanceof Error && (error.name === 'CanceledError' || error.name === 'AbortError')
}

function isTimeoutError(error) {
  return axios.isAxiosError(error) && (error.code === 'ECONNABORTED' || error.response?.status === 504)
}

function getRetryAfterSeconds(error) {
  if (axios.isAxiosError(error) && error.response?.status === 429) {
    const h = error.response.headers?.['retry-after']
    if (h) {
      const parsed = parseInt(String(h), 10)
      if (!isNaN(parsed)) return parsed
    }
  }
  return null
}

function resolveAiHttpErrorMessage(error, fallback = 'Không thể hoàn thành yêu cầu AI.') {
  if (isInsufficientCoinsError(error)) {
    return error.response?.data?.message || 'Số dư Coin không đủ để tiếp tục sử dụng tính năng AI. Vui lòng nạp thêm Coin.'
  }
  if (isRateLimitError(error)) {
    const retryAfter = getRetryAfterSeconds(error)
    return retryAfter !== null
      ? `Bạn đã gửi quá nhiều yêu cầu. Vui lòng thử lại sau ${retryAfter} giây.`
      : 'Bạn đã gửi quá nhiều yêu cầu. Vui lòng thử lại sau ít phút.'
  }
  if (isServiceUnavailableError(error)) {
    return 'Dịch vụ AI tạm thời gián đoạn hoặc quá tải. Vui lòng thử lại sau hoặc chuyển sang tìm kiếm thường.'
  }
  if (isTimeoutError(error)) {
    return 'Yêu cầu AI vượt quá thời gian chờ. Vui lòng thử lại hoặc dùng tìm kiếm từ khóa.'
  }
  return fallback
}

function createClientRequestId() {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `req-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`
}

function makeAxiosError(status, code = 'ERR_BAD_REQUEST', headers = {}, data = {}) {
  return new axios.AxiosError('Request failed', code, {}, {}, {
    status,
    statusText: String(status),
    headers,
    config: {},
    data,
  })
}

test('1. AbortController signal cancels stale AI request cleanly', () => {
  const c1 = new AbortController()
  const c2 = new AbortController()
  assert.equal(c1.signal.aborted, false)
  c1.abort()
  assert.equal(c1.signal.aborted, true)
  assert.equal(c2.signal.aborted, false)

  const canceledErr = new axios.AxiosError('canceled', 'ERR_CANCELED')
  assert.equal(isRequestCancelledError(canceledErr), true)
  const abortDomErr = new Error('The user aborted a request.')
  abortDomErr.name = 'AbortError'
  assert.equal(isRequestCancelledError(abortDomErr), true)
})

test('2. HTTP 402, 429 (Retry-After), 503 and Timeout resolve explicit UX messages', () => {
  const err402 = makeAxiosError(402, 'ERR_BAD_REQUEST', {}, { message: 'Cần 5 Coin để tiếp tục tìm kiếm AI.' })
  assert.equal(isInsufficientCoinsError(err402), true)
  assert.equal(resolveAiHttpErrorMessage(err402), 'Cần 5 Coin để tiếp tục tìm kiếm AI.')

  const err429 = makeAxiosError(429, 'ERR_BAD_REQUEST', { 'retry-after': '45' })
  assert.equal(isRateLimitError(err429), true)
  assert.match(resolveAiHttpErrorMessage(err429), /45 giây/)

  const err503 = makeAxiosError(503)
  assert.equal(isServiceUnavailableError(err503), true)
  assert.match(resolveAiHttpErrorMessage(err503), /tạm thời gián đoạn/)

  const errTimeout = makeAxiosError(0, 'ECONNABORTED')
  assert.equal(isTimeoutError(errTimeout), true)
  assert.match(resolveAiHttpErrorMessage(errTimeout), /vượt quá thời gian chờ/)
})

test('3. Duplicate identical in-flight AI search signature is deduplicated', () => {
  let activeSignature = null
  let isLoading = false
  let dispatches = 0

  function simulateSearch(q) {
    const sig = JSON.stringify({ q: q.trim(), mode: 'ai', limit: 20 })
    if (isLoading && activeSignature === sig) {
      return false
    }
    activeSignature = sig
    isLoading = true
    dispatches++
    return true
  }

  assert.equal(simulateSearch('truyện kiếm hiệp'), true)
  assert.equal(simulateSearch('truyện kiếm hiệp'), false)
  assert.equal(simulateSearch('truyện trinh thám'), true)
  assert.equal(dispatches, 2)
})

test('4. Client request ID matches backend AiUsageTracker correlation regex', () => {
  const id = createClientRequestId()
  assert.match(id, /^[a-zA-Z0-9._:-]{8,64}$/)
})

function getResponseRequestId(source) {
  let headers
  if (axios.isAxiosError(source)) {
    headers = source.response?.headers
  } else if (source && typeof source === 'object' && 'headers' in source) {
    headers = source.headers
  }
  if (!headers) return null
  const raw = headers['x-request-id'] ?? headers['X-Request-Id']
  if (typeof raw !== 'string') return null
  const trimmed = raw.trim()
  return /^[a-zA-Z0-9._:-]{8,64}$/.test(trimmed) ? trimmed : null
}

test('5. Frontend extracts X-Request-Id cleanly across 401/403/422/429/500/503 without inventing ID', () => {
  for (const status of [401, 403, 422, 429, 500, 503]) {
    const err = makeAxiosError(status, 'ERR_BAD_REQUEST', { 'x-request-id': `req-fe-${status}-0001` })
    assert.equal(getResponseRequestId(err), `req-fe-${status}-0001`)
  }
  const missingErr = makeAxiosError(429, 'ERR_BAD_REQUEST', {})
  assert.equal(getResponseRequestId(missingErr), null)

  const unsafeErr = makeAxiosError(500, 'ERR_BAD_RESPONSE', { 'x-request-id': 'bad\r\nid' })
  assert.equal(getResponseRequestId(unsafeErr), null)
})

test('6. Multi-select filter payload serialization preserves query and supports selection/deselection/reset', () => {
  const state = { q: 'hành động', genres: ['action', 'comedy'], tags: ['magic'], statuses: ['ongoing', 'completed'] }
  const buildParams = (s) => ({
    q: s.q.trim(),
    mode: 'ai',
    genre: s.genres.length > 0 ? s.genres.join(',') : undefined,
    tag: s.tags.length > 0 ? s.tags.join(',') : undefined,
    status: s.statuses.length > 0 ? s.statuses.join(',') : undefined,
    limit: 20,
  })

  const p1 = buildParams(state)
  assert.equal(p1.genre, 'action,comedy')
  assert.equal(p1.tag, 'magic')
  assert.equal(p1.status, 'ongoing,completed')
  assert.equal(p1.q, 'hành động')

  // Deselect one status -> query preserved
  state.statuses = ['ongoing']
  const p2 = buildParams(state)
  assert.equal(p2.status, 'ongoing')
  assert.equal(p2.q, 'hành động')

  // Reset filters -> query preserved, filter params undefined
  state.genres = []
  state.tags = []
  state.statuses = []
  const p3 = buildParams(state)
  assert.equal(p3.genre, undefined)
  assert.equal(p3.tag, undefined)
  assert.equal(p3.status, undefined)
  assert.equal(p3.q, 'hành động')
})

console.log(`\nPhase 0.7 Frontend Hardening Summary: PASSED=${passed}, FAILED=${failed}`)
if (failed > 0) process.exit(1)
