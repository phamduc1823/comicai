/**
 * CAI-CHATBOT-P1: chatbot store and widget tests.
 * Loads the real modules through Vite SSR; HTTP is faked with an axios adapter,
 * so nothing leaves this process.
 */
import assert from 'node:assert/strict'
import { fileURLToPath } from 'node:url'
import { createServer } from 'vite'

const vite = await createServer({
  root: fileURLToPath(new URL('..', import.meta.url)),
  server: { middlewareMode: true, hmr: false },
  appType: 'custom',
  logLevel: 'error',
})
const load = (path) => vite.ssrLoadModule(path)

let failed = 0
let passed = 0
async function test(name, fn) {
  try {
    await fn()
    passed++
    console.log(`✅ PASS: ${name}`)
  } catch (err) {
    failed++
    console.error(`❌ FAIL: ${name}`)
    console.error(err)
  }
}

const { createSSRApp, h } = await import('vue')
const { renderToString } = await import('vue/server-renderer')
const { createPinia, setActivePinia } = await import('pinia')
const { createRouter, createMemoryHistory } = await import('vue-router')
const { httpClient } = await load('/src/services/httpClient.ts')
const { useChatbotStore } = await load('/src/stores/chatbot.ts')
const { useWalletStore } = await load('/src/stores/wallet.ts')
const { useAuthStore } = await load('/src/stores/auth.ts')
const { default: FloatingChatbot } = await load('/src/components/chatbot/FloatingChatbot.vue')

const status = (over = {}) => ({
  ai_available: true,
  free_limit: 1,
  free_remaining: 1,
  price: 2,
  balance: 10,
  max_message_length: 500,
  next_reset_at: '2026-12-17T00:00:00+07:00',
  ...over,
})

let calls = []
let handler = () => ({})
httpClient.defaults.adapter = async (config) => {
  calls.push(config)
  const { code = 200, body } = await handler(config)
  const response = { data: body, status: code, statusText: '', headers: {}, config }
  if (code >= 400) {
    const { AxiosError } = await import('axios')
    throw new AxiosError('fail', 'ERR', config, null, response)
  }
  return response
}
const ok = (data) => ({ body: { status: 'success', data } })
const fail = (code, message, data) => ({ code, body: { status: 'error', message, data } })
const answered = (over = {}) =>
  ok({
    ...status({ free_remaining: 0 }),
    outcome: 'answered',
    charged: 0,
    messages: [
      { id: 1, role: 'user', content: 'Gợi ý truyện' },
      { id: 2, role: 'assistant', content: 'Đây nhé', comics: [] },
    ],
    ...over,
  })
const sentBody = (i) => JSON.parse(calls[i].data)

function freshStore() {
  setActivePinia(createPinia())
  calls = []
  return useChatbotStore()
}

await test('send stores the server messages and never sends a user id or price', async () => {
  const store = freshStore()
  handler = () => answered()
  store.draft = '  Gợi ý truyện  '
  await store.send()
  assert.deepEqual(store.messages.map((m) => m.id), [1, 2])
  assert.equal(store.draft, '')
  assert.equal(store.status.free_remaining, 0)
  assert.deepEqual(Object.keys(sentBody(0)).sort(), ['client_request_id', 'message'])
})

await test('retrying the same text reuses the request id; new text gets a new one', async () => {
  const store = freshStore()
  handler = () => fail(503, 'AI đang bận', status())
  store.draft = 'Gợi ý truyện'
  await store.send()
  assert.equal(store.draft, 'Gợi ý truyện', 'text is kept for retry')
  assert.equal(store.messages.length, 0)
  assert.equal(store.chatError, 'AI đang bận')
  await store.send()
  store.draft = 'Câu khác'
  await store.send()
  assert.equal(sentBody(0).client_request_id, sentBody(1).client_request_id)
  assert.notEqual(sentBody(1).client_request_id, sentBody(2).client_request_id)
})

await test('a second send is ignored while one is in flight', async () => {
  const store = freshStore()
  let release
  handler = () => new Promise((resolve) => (release = () => resolve(answered())))
  store.draft = 'Gợi ý truyện'
  const first = store.send()
  store.draft = 'Gợi ý truyện'
  await store.send()
  await new Promise((r) => setTimeout(r, 0))
  assert.equal(calls.length, 1)
  release()
  await first
  assert.equal(store.isSending, false)
})

await test('insufficient Coin flags the top-up prompt and updates the wallet balance', async () => {
  const store = freshStore()
  useWalletStore().wallet = { balance: 10 }
  handler = () => fail(402, 'Không đủ Coin', status({ free_remaining: 0, balance: 1 }))
  store.draft = 'Gợi ý truyện'
  await store.send()
  assert.equal(store.needsTopUp, true)
  assert.equal(useWalletStore().balance, 1)
})

await test('an unbilled notice is shown as an assistant reply', async () => {
  const store = freshStore()
  handler = () => answered({ outcome: 'refused', messages: [], notice: 'Mình chỉ hỗ trợ về truyện.' })
  store.draft = 'Thời tiết?'
  await store.send()
  assert.deepEqual(store.messages.map((m) => m.role), ['user', 'assistant'])
})

await test('a late response is dropped after the account changes', async () => {
  const store = freshStore()
  let release
  handler = () => new Promise((resolve) => (release = () => resolve(answered())))
  store.draft = 'Gợi ý truyện'
  const pending = store.send()
  await new Promise((r) => setTimeout(r, 0))
  store.reset()
  release()
  await pending
  assert.equal(store.messages.length, 0)
  assert.equal(store.status, null)
  assert.equal(store.isSending, false)
})

await test('history and status load together; clearing empties the list', async () => {
  const store = freshStore()
  handler = (config) => {
    if (config.url === '/chatbot/bootstrap') return ok(status())
    return ok({ messages: [{ id: 7, role: 'user', content: 'cũ' }] })
  }
  await store.loadChat()
  assert.equal(store.messages.length, 1)
  await store.clearChat()
  assert.equal(store.messages.length, 0)
  assert.equal(calls.at(-1).method, 'delete')
})

await test('system assistant appends the question and the answer with its link', async () => {
  const store = freshStore()
  handler = () => ok({ id: 'help_topup', title: 'Nạp', answer: 'Vào Ví', comics: [], link: { label: 'Ví', to: '/wallet' } })
  await store.ask('help_topup', 'Nạp Coin thế nào?')
  assert.equal(store.systemMessages.length, 2)
  assert.equal(store.systemMessages[1].link.to, '/wallet')
})

await test('a server error keeps its reference code for tracing', async () => {
  const store = freshStore()
  handler = () => ({ code: 500, body: { message: 'Lỗi hệ thống.', error_reference: 'ERR-1234ABCD' } })
  await store.loadChat()
  assert.equal(store.chatError, 'Lỗi hệ thống. (Mã tham chiếu: ERR-1234ABCD)')
  store.draft = 'Gợi ý truyện'
  await store.send()
  assert.match(store.chatError, /ERR-1234ABCD/)
})

async function render(path, { user = null, prepare } = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const Empty = { render: () => null }
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:all(.*)*', component: Empty }] })
  await router.push(path)
  useAuthStore().user = user
  prepare?.(useChatbotStore())
  const app = createSSRApp({ render: () => h(FloatingChatbot) })
  app.use(pinia).use(router)
  return renderToString(app)
}
const reader = { id: 5, name: 'Reader', role: 'reader' }

await test('the bubble is closed by default and hidden on admin and sign-in pages', async () => {
  assert.match(await render('/'), /Mở chatbot BlueToon/)
  assert.doesNotMatch(await render('/'), /id="chatbot-window"/)
  for (const path of ['/admin', '/admin/users', '/login', '/register']) {
    assert.doesNotMatch(await render(path), /floating-chatbot/, path)
  }
})

await test('a guest sees the login prompt and no input', async () => {
  const html = await render('/comics', { prepare: (s) => (s.isOpen = true) })
  assert.match(html, /Vui lòng đăng nhập/)
  assert.match(html, /href="\/login\?redirect=\/comics"/)
  assert.doesNotMatch(html, /<textarea/)
})

await test('a signed-in user sees both tabs; the AI tab shows price, balance and top-up', async () => {
  const system = await render('/', { user: reader, prepare: (s) => (s.isOpen = true) })
  assert.match(system, /Trợ lý BlueToon/)
  assert.match(system, /Chat với AI/)
  const ai = await render('/', {
    user: reader,
    prepare: (s) => {
      s.isOpen = true
      s.activeTab = 'ai'
      s.status = status({ free_remaining: 0, balance: 1 })
      s.messages = [
        { id: 1, role: 'assistant', content: '<img src=x>', comics: [{ id: 3, title: 'Truyện A', slug: 'truyen-a' }] },
      ]
    },
  })
  assert.match(ai, /2 Coin/)
  assert.match(ai, /href="\/wallet"/)
  assert.match(ai, /href="\/comics\/truyen-a"/)
  assert.match(ai, /&lt;img src=x&gt;/, 'reply text is escaped, not rendered as HTML')
})

await vite.close()
console.log(`\n${passed} passed, ${failed} failed`)
process.exit(failed ? 1 : 0)
