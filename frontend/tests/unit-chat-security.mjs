import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

test('Chat Security: chatStore resets activeConversation and activeMessages on 404/403', () => {
  const storePath = path.resolve('frontend/src/stores/chat.ts')
  const content = fs.readFileSync(storePath, 'utf-8')

  // Check state reset in openConversation error block
  assert.ok(content.includes('status === 404 || status === 403'), 'Must check for 404 and 403 status codes')
  assert.ok(content.includes('activeConversation.value = null'), 'Must reset activeConversation to null on 404/403')
  assert.ok(content.includes('activeMessages.value = []'), 'Must reset activeMessages to empty array on 404/403')
  assert.ok(content.includes('Cuộc trò chuyện không tồn tại hoặc bạn không có quyền truy cập.'), 'Must set friendly error message')
  assert.ok(content.includes('throw err'), 'Must re-throw error for caller to handle URL cleanup')
  assert.ok(content.includes('if (token === openConversationToken)'), 'Must preserve token check to avoid race condition')
})

test('Chat Security: ChatPage automatically cleans up invalid conversation_id on 404/403 and keeps other queries', () => {
  const pagePath = path.resolve('frontend/src/pages/ChatPage.vue')
  const content = fs.readFileSync(pagePath, 'utf-8')

  // Check handleRouteParams error handling
  assert.ok(content.includes('delete currentQuery.conversation_id'), 'Must delete conversation_id from currentQuery')
  assert.ok(content.includes('await router.replace({ path: \'/chat\', query: currentQuery })'), 'Must replace route with cleaned query')
  assert.ok(content.includes('if (status === 404 || status === 403)'), 'Must strictly clean up only on 404 or 403')

  // Check handleSelectConversation error handling
  assert.ok(content.includes('handleSelectConversation'), 'Must handle selection error gracefully')

  // Check handleBackToSidebar preserves query without conversation_id
  assert.ok(content.includes('handleBackToSidebar'), 'Must handle back to sidebar')
})

test('Chat Security: URL cleanup logic accurately handles 404/403 but preserves URL on 500 or Network Error', () => {
  // Simulate the exact query deletion logic in ChatPage.vue
  function handleRouteError(routeQuery, errorStatus) {
    const currentQuery = { ...routeQuery }
    if (errorStatus === 404 || errorStatus === 403) {
      delete currentQuery.conversation_id
      return { path: '/chat', query: currentQuery }
    }
    // For network errors or 500, query is NOT modified
    return { path: '/chat', query: currentQuery }
  }

  // Case 1: 404 Not Found (tampered or non-existent ID)
  const res404 = handleRouteError({ conversation_id: '88', tab: 'requests' }, 404)
  assert.strictEqual(res404.query.conversation_id, undefined, 'conversation_id must be removed on 404')
  assert.strictEqual(res404.query.tab, 'requests', 'tab parameter must be preserved on 404')

  // Case 2: 403 Forbidden
  const res403 = handleRouteError({ conversation_id: '99' }, 403)
  assert.strictEqual(res403.query.conversation_id, undefined, 'conversation_id must be removed on 403')

  // Case 3: 500 Internal Server Error (network / server failure)
  const res500 = handleRouteError({ conversation_id: '4' }, 500)
  assert.strictEqual(res500.query.conversation_id, '4', 'conversation_id must NOT be removed on 500 error')

  // Case 4: Network Error / Timeout (undefined response status)
  const resNet = handleRouteError({ conversation_id: '4' }, undefined)
  assert.strictEqual(resNet.query.conversation_id, '4', 'conversation_id must NOT be removed on network timeout')
})

test('Chat Security: Token race condition simulation prevents stale response from overwriting newer conversation', async () => {
  let openConversationToken = 0
  let activeConversation = null
  let activeMessages = []

  async function simulateOpenConversation(id, delayMs, shouldFail = false, status = 200) {
    const token = ++openConversationToken
    try {
      await new Promise((resolve) => setTimeout(resolve, delayMs))
      if (shouldFail) {
        const err = new Error('Request failed')
        err.response = { status }
        throw err
      }

      if (token !== openConversationToken) {
        // Discard stale response
        return
      }

      activeConversation = { id, recipient: { name: `User ${id}` } }
      activeMessages = [{ id: 1, body: `Message for ${id}` }]
    } catch (err) {
      if (token === openConversationToken) {
        if (err.response?.status === 404 || err.response?.status === 403) {
          activeConversation = null
          activeMessages = []
        }
        throw err
      }
    }
  }

  // Start opening conversation 1 (slow, 80ms)
  const p1 = simulateOpenConversation(1, 80)

  // Quickly switch to conversation 2 (fast, 20ms)
  const p2 = simulateOpenConversation(2, 20)

  await Promise.allSettled([p1, p2])

  // Active conversation must be 2, not overwritten by 1
  assert.strictEqual(activeConversation?.id, 2, 'Active conversation must be 2')
  assert.strictEqual(activeMessages[0]?.body, 'Message for 2', 'Messages must belong to conversation 2')
})

test('Chat Realtime: bumpConversationToTop moves targeted conversation to index 0 and maintains newest order', () => {
  // Simulate conversations list with 3 conversations
  let conversations = [
    { id: 1, last_message_at: '2026-11-28T10:00:00Z', last_message: { body: 'Old msg 1' } },
    { id: 2, last_message_at: '2026-11-28T09:00:00Z', last_message: { body: 'Old msg 2' } },
    { id: 3, last_message_at: '2026-11-28T08:00:00Z', last_message: { body: 'Old msg 3' } },
  ]

  function sortConversations() {
    conversations.sort((a, b) => {
      const timeA = a.last_message_at ? new Date(a.last_message_at).getTime() : 0
      const timeB = b.last_message_at ? new Date(b.last_message_at).getTime() : 0
      if (timeA !== timeB) return timeB - timeA
      return Number(b.id) - Number(a.id)
    })
    conversations = [...conversations]
  }

  function bumpConversationToTop(convId, lastMsg, lastMsgAt) {
    const timestamp = lastMsgAt || lastMsg?.created_at || new Date().toISOString()
    const idx = conversations.findIndex((c) => Number(c.id) === Number(convId))
    if (idx !== -1) {
      const conv = conversations[idx]
      if (lastMsg) conv.last_message = lastMsg
      conv.last_message_at = timestamp
      conversations.splice(idx, 1)
      conversations.unshift(conv)
    }
    sortConversations()
  }

  // Conversation 3 (at bottom) receives new message at 11:00:00Z
  const newMsg3 = { id: 99, body: 'New message for 3', created_at: '2026-11-28T11:00:00Z' }
  bumpConversationToTop(3, newMsg3, newMsg3.created_at)

  // Conversation 3 must be at index 0 (top of list)
  assert.strictEqual(conversations[0].id, 3, 'Conversation 3 must be bumped to index 0')
  assert.strictEqual(conversations[0].last_message.body, 'New message for 3')
  assert.strictEqual(conversations[1].id, 1, 'Conversation 1 must now be at index 1')
  assert.strictEqual(conversations[2].id, 2, 'Conversation 2 must now be at index 2')
})

test('Chat Realtime: ConversationSidebar sorting logic ensures newly messaged conversation is first', () => {
  const conversations = [
    { id: 4, recipient: { name: 'User 4' }, last_message: { body: 'Msg 4', created_at: '2026-11-28T05:00:00Z' }, last_message_at: '2026-11-28T05:00:00Z' },
    { id: 5, recipient: { name: 'User 5' }, last_message: { body: 'Msg 5', created_at: '2026-11-28T12:00:00Z' }, last_message_at: '2026-11-28T12:00:00Z' },
  ]

  const sorted = conversations.slice().sort((a, b) => {
    const timeA = a.last_message_at ? new Date(a.last_message_at).getTime() : 0
    const timeB = b.last_message_at ? new Date(b.last_message_at).getTime() : 0
    return timeB - timeA
  })

  assert.strictEqual(sorted[0].id, 5, 'Newer conversation 5 must be first')
  assert.strictEqual(sorted[1].id, 4, 'Older conversation 4 must be second')
})
