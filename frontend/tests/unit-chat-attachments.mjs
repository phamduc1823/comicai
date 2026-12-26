/**
 * Đính kèm trong chat: chạy store và service thật (qua Vite SSR), chỉ giả lập tầng HTTP.
 * 1. Tin realtime chỉ có chữ thì người nhận tự tải ảnh, truyện.
 * 2. Tin đầu tiên của cuộc trò chuyện mới gửi kèm ảnh, truyện.
 */
import assert from 'node:assert/strict'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { createServer } from 'vite'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const vite = await createServer({
  root,
  appType: 'custom',
  logLevel: 'error',
  server: { middlewareMode: true, hmr: false, ws: false },
  optimizeDeps: { noDiscovery: true },
})

try {
  const { createPinia, setActivePinia } = await vite.ssrLoadModule('pinia')
  const { useChatStore } = await vite.ssrLoadModule('/src/stores/chat.ts')
  const { httpClient } = await vite.ssrLoadModule('/src/services/httpClient.ts')

  const attachments = { images: [{ path: 'a.png', url: '/a.png', name: 'a.png', size: 1 }], comic: null, post: null }
  const event = (id, type, extra = {}) => ({
    id, conversation_id: 7, sender_id: 2, type, body: '', client_message_id: `c-${id}`, created_at: '2026-12-26T00:00:00Z', ...extra,
  })
  const flush = (ms = 20) => new Promise((resolve) => setTimeout(resolve, ms))

  let messageRequests = []
  let failuresLeft = 0
  let posted = null
  httpClient.get = async (url, config) => {
    if (url === '/chat/conversations/7/messages') {
      messageRequests.push(config.params)
      if (failuresLeft-- > 0) throw new Error('chưa lưu xong')
      return { data: { data: [event(config.params.after_id + 1, 'image', { attachments })], meta: {} } }
    }
    return { data: { data: [], meta: {} } }
  }
  httpClient.post = async (url, body) => {
    if (!url.includes('/messages')) return { data: { data: {} } }
    posted = { url, body }
    return { data: { data: event(50, 'image', { sender_id: 1, attachments }), conversation: { id: 7, participants: [{}], recipient: { id: 2 } } } }
  }

  const openStore = (id) => {
    setActivePinia(createPinia())
    const store = useChatStore()
    store.setChatViewActive(true)
    store.setWindowVisible(true)
    store.activeConversation = { id, recipient: { id: 2 }, participants: [], last_message: null }
    messageRequests = []
    failuresLeft = 0
    posted = null
    return store
  }

  // 1a. Hai sự kiện cho cùng một tin: chỉ tải một lần, đủ ảnh, không nhân đôi tin
  let store = openStore(7)
  store.handleMessageSent(event(10, 'image'), 1)
  store.handleConversationUpdated({ conversation_id: 7, last_message: event(10, 'image'), unread_count: 1 }, 1)
  await flush()
  assert.deepEqual(messageRequests, [{ after_id: 9, limit: 1 }])
  assert.equal(store.activeMessages.length, 1)
  assert.deepEqual(store.activeMessages[0].attachments, attachments)

  // 1b. Sự kiện lặp đến muộn không xóa mất ảnh đã tải
  store.handleConversationUpdated({ conversation_id: 7, last_message: event(10, 'image'), unread_count: 1 }, 1)
  await flush()
  assert.deepEqual(store.activeMessages[0].attachments, attachments)
  assert.equal(messageRequests.length, 1)

  // 1c. Tin chỉ có chữ thì không gọi thêm API
  store.handleMessageSent(event(11, 'text', { body: 'chào' }), 1)
  await flush()
  assert.equal(messageRequests.length, 1)

  // 1d. Lần tải đầu lỗi thì tự thử lại
  store = openStore(7)
  failuresLeft = 1
  store.handleMessageSent(event(12, 'comic'), 1)
  await flush(700)
  assert.equal(messageRequests.length, 2)
  assert.ok(store.activeMessages[0].attachments)

  // 2a. Tin đầu tiên chỉ có ảnh: gửi multipart, có đủ file
  store = openStore(0)
  await store.sendMessage('', 'text', 1, { images: [new File(['x'], 'a.png', { type: 'image/png' })], comic_id: 9 })
  assert.equal(posted.url, '/chat/direct/2/messages')
  assert.ok(posted.body instanceof FormData)
  assert.equal(posted.body.getAll('images[]').length, 1)
  assert.equal(posted.body.get('comic_id'), '9')

  // 2b. Tin đầu tiên chỉ có truyện: gửi JSON kèm comic_id
  store = openStore(0)
  await store.sendMessage('', 'text', 1, { comic_id: 9 })
  assert.equal(posted.body.comic_id, 9)

  console.log('PASS: unit-chat-attachments')
} finally {
  await vite.close()
}
process.exit(0)
