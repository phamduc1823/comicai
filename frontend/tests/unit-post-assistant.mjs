/**
 * CAI-AI-POST-P1: composable, component and integration tests.
 * Loads the real modules through Vite SSR; HTTP is faked with an axios adapter.
 */
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { fileURLToPath } from 'node:url'
import { createServer } from 'vite'

const root = new URL('..', import.meta.url)
const read = (path) => fs.readFileSync(new URL(path, root), 'utf8')
const vite = await createServer({
  root: fileURLToPath(root),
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

const { createPinia, setActivePinia } = await import('pinia')
const { httpClient } = await load('/src/services/httpClient.ts')
const { usePostAssistant, mergeDraft, resetPostAssistantRetry } = await load('/src/composables/usePostAssistant.ts')
const { useWalletStore } = await load('/src/stores/wallet.ts')

const status = (over = {}) => ({
  ai_available: true,
  free_limit: 1,
  free_remaining: 1,
  price: 5,
  balance: 20,
  next_reset_at: '2026-12-17T00:00:00+07:00',
  max_topic_length: 500,
  styles: [{ value: 'natural', label: 'Tự nhiên' }],
  lengths: [{ value: 'medium', label: 'Vừa' }],
  ...over,
})

let calls = []
let handler
httpClient.defaults.adapter = async (config) => {
  calls.push(config)
  const reply = await handler(config)
  if (reply.network) throw Object.assign(new Error('Network Error'), { config })
  const response = { data: reply.body, status: reply.code, statusText: '', headers: {}, config }
  if (reply.code >= 400) throw Object.assign(new Error('HTTP'), { response, config, isAxiosError: true })
  return response
}
const ok = (data) => ({ code: 200, body: { status: 'success', data } })
const generated = (over = {}) =>
  ok({ mode: 'write', content: 'Bản nháp', billing: { charged: 0, used_free: true, balance: 20 }, assistant: status({ free_remaining: 0 }), ...over })
const sent = (i) => JSON.parse(calls.filter((c) => c.method === 'post')[i].data)

async function fresh(over) {
  setActivePinia(createPinia())
  resetPostAssistantRetry()
  calls = []
  handler = () => ok(status(over))
  const assistant = usePostAssistant()
  await assistant.load()
  assistant.topic.value = 'Cảm nhận về truyện'
  return assistant
}

await test('shows the free generation first, then the 5 Coin price and balance', async () => {
  const free = await fresh()
  assert.match(free.costLabel.value, /miễn phí/)
  const paid = await fresh({ free_remaining: 0, balance: 12 })
  assert.equal(paid.costLabel.value, 'Lượt này tốn 5 Coin · Số dư 12 Coin.')
})

await test('cannot generate without enough Coin, a topic or an available provider', async () => {
  assert.equal((await fresh({ free_remaining: 0, balance: 4 })).canGenerate.value, false)
  assert.equal((await fresh({ ai_available: false })).canGenerate.value, false)
  const empty = await fresh()
  empty.topic.value = '   '
  assert.equal(empty.canGenerate.value, false)
})

await test('write sends length and comic; the result fills the preview and the wallet', async () => {
  const assistant = await fresh()
  useWalletStore().wallet = { balance: 20 }
  assistant.comicId.value = 7
  handler = () => generated({ assistant: status({ free_remaining: 0, balance: 15 }), billing: { charged: 5, used_free: false, balance: 15 } })
  await assistant.generate()
  assert.deepEqual(Object.keys(sent(0)).sort(), ['client_request_id', 'comic_id', 'length', 'mode', 'style', 'topic'])
  assert.equal(assistant.draft.value, 'Bản nháp')
  assert.equal(assistant.lastCharge.value, 'Đã trừ 5 Coin.')
  assert.equal(useWalletStore().balance, 15)
})

await test('ideas omit the length; choosing one prepares a write without sending it', async () => {
  const assistant = await fresh()
  assistant.mode.value = 'ideas'
  handler = () => generated({ mode: 'ideas', content: undefined, ideas: [{ title: 'A', description: 'B' }] })
  await assistant.generate()
  assert.equal('length' in sent(0), false)
  assert.equal(assistant.ideas.value.length, 1)
  assistant.useIdea(assistant.ideas.value[0])
  assert.equal(assistant.mode.value, 'write')
  assert.equal(assistant.topic.value, 'A: B')
  assert.equal(calls.filter((c) => c.method === 'post').length, 1)
})

await test('regenerating uses a new request id; a lost connection reuses it', async () => {
  const assistant = await fresh()
  handler = () => generated()
  await assistant.generate()
  await assistant.generate()
  assert.notEqual(sent(0).client_request_id, sent(1).client_request_id)

  handler = () => ({ network: true })
  await assistant.generate()
  assert.match(assistant.error.value, /không bị trừ hai lần/)
  handler = () => generated()
  await assistant.generate()
  assert.equal(sent(2).client_request_id, sent(3).client_request_id)

  handler = () => ({ code: 500, body: { message: 'Lỗi hệ thống.' } })
  await assistant.generate()
  handler = () => generated()
  await assistant.generate()
  assert.equal(sent(4).client_request_id, sent(5).client_request_id)
})

await test('a second request is ignored while one is in flight', async () => {
  const assistant = await fresh()
  let release
  handler = () => new Promise((resolve) => (release = () => resolve(generated())))
  const first = assistant.generate()
  assert.equal(assistant.isGenerating.value, true)
  await assistant.generate()
  await new Promise((r) => setTimeout(r, 0))
  assert.equal(calls.filter((c) => c.method === 'post').length, 1)
  release()
  await first
  assert.equal(assistant.isGenerating.value, false)
})

await test('a server error shows its message and refreshes the quota', async () => {
  const assistant = await fresh()
  handler = () => ({
    code: 422,
    body: { status: 'error', error_code: 'PROVIDER_SAFETY_REFUSAL', message: 'AI từ chối viết nội dung này.', data: { assistant: status({ free_remaining: 0 }) } },
  })
  await assistant.generate()
  assert.match(assistant.error.value, /từ chối/)
  assert.equal(assistant.isFree.value, false)
})

await test('a rejected answer (e.g. SPII) leaves nothing to apply', async () => {
  const assistant = await fresh()
  handler = () => ({
    code: 502,
    body: { status: 'error', error_code: 'INVALID_MODEL_RESPONSE', message: 'AI trả về nội dung không hợp lệ.', data: { assistant: status() } },
  })
  await assistant.generate()
  assert.equal(assistant.draft.value, '')
  assert.equal(assistant.ideas.value.length, 0)
  assert.equal(assistant.isFree.value, true)
})

await test('applying never drops existing text unless replace is chosen', () => {
  assert.equal(mergeDraft('', 'mới', 'append'), 'mới')
  assert.equal(mergeDraft('cũ', 'mới', 'append'), 'cũ\n\nmới')
  assert.equal(mergeDraft('cũ', 'mới', 'replace'), 'mới')
})

await test('the component renders the notice, both modes and no post button', async () => {
  const { createSSRApp, h } = await import('vue')
  const { renderToString } = await import('vue/server-renderer')
  const { default: AiPostAssistant } = await load('/src/components/community/AiPostAssistant.vue')
  const pinia = createPinia()
  setActivePinia(pinia)
  handler = () => ok(status())
  const app = createSSRApp({ render: () => h(AiPostAssistant, { modelValue: '', comics: [] }) })
  app.use(pinia)
  const closed = await renderToString(app)
  assert.match(closed, /AI hỗ trợ viết bài/)
  assert.doesNotMatch(closed, /Đăng bài/)

  const template = read('src/components/community/AiPostAssistant.vue')
  assert.match(template, /sẽ được gửi tới Google Gemini/)
  for (const label of ['Viết bài mới', 'Gợi ý ý tưởng', 'Thay thế', 'Chèn vào cuối', 'Hoàn tác']) {
    assert.ok(template.includes(label), label)
  }
  assert.match(template, /:disabled="!canGenerate \|\| !consented"/)
  assert.doesNotMatch(template, /type="submit"/)
  assert.match(template, /auto-fit, minmax\(160px, 1fr\)/, 'controls wrap on narrow screens')
})

await test('the form offers it only for new posts and the wallet names the feature', () => {
  assert.match(read('src/components/community/PostFormModal.vue'), /<AiPostAssistant\s+v-if="!isEditMode"/)
  const wallet = read('src/pages/WalletPage.vue')
  assert.match(wallet, /ai_post_request' \? 'AI hỗ trợ viết bài'/)
  assert.match(wallet, /formatTransactionType\(tx\.type, tx\)\.label/)
})

await vite.close()
console.log(`\n${passed} passed, ${failed} failed`)
process.exit(failed ? 1 : 0)
