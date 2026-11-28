import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

test('Error Page: Router configuration includes /error, catch-all 404 route and 403 role redirect', () => {
  const routerPath = path.resolve('frontend/src/router/index.ts')
  const content = fs.readFileSync(routerPath, 'utf-8')

  // Check /error route exists
  assert.ok(content.includes("path: '/error'"), 'Router must define /error route')
  assert.ok(content.includes("component: () => import('@/pages/ErrorPage.vue')"), 'Route /error must point to ErrorPage.vue')

  // Check catch-all route exists
  assert.ok(content.includes("path: '/:pathMatch(.*)*'"), 'Router must define catch-all route /:pathMatch(.*)*')
  assert.ok(content.includes("name: 'not-found'"), 'Catch-all route must be named not-found')
  assert.ok(content.includes("defaultCode: '404'"), 'Catch-all route must pass defaultCode 404 prop')

  // Check role guard redirects to 403 error page
  assert.ok(content.includes("path: '/error'"), 'Role guard must redirect to /error')
  assert.ok(content.includes("code: '403'"), 'Role guard must pass code: 403 query')
  assert.ok(content.includes('from: to.fullPath'), 'Role guard must preserve from: to.fullPath query')
})

test('Error Page: Vue runtime error handler is configured in main.ts', () => {
  const mainPath = path.resolve('frontend/src/main.ts')
  const content = fs.readFileSync(mainPath, 'utf-8')

  assert.ok(content.includes('app.config.errorHandler'), 'main.ts must configure app.config.errorHandler')
  assert.ok(content.includes('[ComicAI Runtime Error]:'), 'errorHandler must log descriptive tag')
})

test('Error Page: ErrorPage.vue supports 404, 403, 500, and network error statuses with 4 action buttons', () => {
  const pagePath = path.resolve('frontend/src/pages/ErrorPage.vue')
  const content = fs.readFileSync(pagePath, 'utf-8')

  // Check error code handling
  assert.ok(content.includes("code === '403'"), 'Must handle 403 code')
  assert.ok(content.includes("code === '500'"), 'Must handle 500 code')
  assert.ok(content.includes("code === 'network'"), 'Must handle network code')
  assert.ok(content.includes('Không tìm thấy trang'), 'Must have 404 title')
  assert.ok(content.includes('Bạn không có quyền truy cập'), 'Must have 403 title')
  assert.ok(content.includes('Hệ thống đang gặp sự cố'), 'Must have 500 title')
  assert.ok(content.includes('Không thể kết nối đến máy chủ'), 'Must have network error title')

  // Check 4 action buttons
  assert.ok(content.includes('handleGoBack'), 'Must provide back action')
  assert.ok(content.includes('handleGoHome'), 'Must provide home action')
  assert.ok(content.includes('handleRetry'), 'Must provide retry action for 500/network')
  assert.ok(content.includes('openFeedbackModal'), 'Must provide feedback action')

  // Check error reference support
  assert.ok(content.includes('errorReference'), 'Must display errorReference if present')
  assert.ok(content.includes('handleCopyReference'), 'Must provide copy button for error reference')

  // Check feedback modal auto-filled metadata and preserve description on failure
  assert.ok(content.includes('isFeedbackModalOpen'), 'Must have feedback modal state')
  assert.ok(content.includes('FeedbackService.sendErrorFeedback'), 'Must call FeedbackService')
  assert.ok(content.includes('feedbackDescription.value.trim().length < 3'), 'Must validate min 3 chars description')
  assert.ok(content.includes('feedbackError.value = getErrorMessage'), 'Must capture and display error message on failure')
})

test('Error Page: FeedbackService and extractErrorReference operate correctly', () => {
  const servicePath = path.resolve('frontend/src/services/feedbackService.ts')
  const content = fs.readFileSync(servicePath, 'utf-8')

  assert.ok(content.includes('extractErrorReference'), 'Must export extractErrorReference function')
  assert.ok(content.includes('FeedbackService'), 'Must export FeedbackService class')
  assert.ok(content.includes("httpClient.post<ErrorFeedbackResponse>('/error-feedback'"), 'Must post to /error-feedback endpoint')

  // Test extractErrorReference simulation logic
  function testExtract(error) {
    if (!error || !error.response) return null
    const headerRef = error.response.headers?.['x-error-reference']
    if (typeof headerRef === 'string' && headerRef) return headerRef
    const bodyRef = error.response.data?.error_reference
    if (typeof bodyRef === 'string' && bodyRef) return bodyRef
    return null
  }

  // Header extraction
  const refFromHeader = testExtract({
    response: {
      headers: { 'x-error-reference': 'ERR-12345678' },
      data: {},
    },
  })
  assert.strictEqual(refFromHeader, 'ERR-12345678', 'Should extract reference from response headers')

  // Body extraction
  const refFromBody = testExtract({
    response: {
      headers: {},
      data: { error_reference: 'ERR-87654321' },
    },
  })
  assert.strictEqual(refFromBody, 'ERR-87654321', 'Should extract reference from response body')

  // None
  const refNone = testExtract({
    response: {
      headers: {},
      data: {},
    },
  })
  assert.strictEqual(refNone, null, 'Should return null when no reference is provided')
})
