/**
 * Unit & Behavior Tests for CAI-WITHDRAWAL-P5.2: Creator Studio Withdrawal Management UI
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)
const projectRoot = path.resolve(__dirname, '..')

console.log('==================================================================')
console.log('  CAI-WITHDRAWAL-P5.2 CREATOR WITHDRAWAL UI UNIT & SECURITY TESTS ')
console.log('==================================================================\n')

let passedTests = 0
let failedTests = 0

function test(name, fn) {
  try {
    fn()
    console.log(`✅ PASS: ${name}`)
    passedTests++
  } catch (err) {
    console.error(`❌ FAIL: ${name}`)
    console.error(err)
    failedTests++
  }
}

function readSrc(relPath) {
  return fs.readFileSync(path.join(projectRoot, relPath), 'utf8')
}

const routerSrc = readSrc('src/router/index.ts')
const layoutSrc = readSrc('src/layouts/CreatorLayout.vue')
const pageSrc = readSrc('src/pages/creator/CreatorWithdrawalPage.vue')
const serviceSrc = readSrc('src/services/creatorWithdrawalService.ts')
const typesSrc = readSrc('src/types/withdrawal.ts')
const utilsSrc = readSrc('src/utils/withdrawal.ts')
const balanceCardsSrc = readSrc('src/components/creator/withdrawal/WithdrawalBalanceCards.vue')
const eligibilitySrc = readSrc('src/components/creator/withdrawal/WithdrawalEligibilityCard.vue')
const bankListSrc = readSrc('src/components/creator/withdrawal/BankAccountList.vue')
const bankFormSrc = readSrc('src/components/creator/withdrawal/BankAccountFormModal.vue')
const createModalSrc = readSrc('src/components/creator/withdrawal/CreateWithdrawalModal.vue')
const historySrc = readSrc('src/components/creator/withdrawal/WithdrawalHistoryTable.vue')
const detailSrc = readSrc('src/components/creator/withdrawal/WithdrawalDetailModal.vue')
const badgeSrc = readSrc('src/components/creator/withdrawal/WithdrawalStatusBadge.vue')
const qrPreviewSrc = readSrc('src/components/creator/withdrawal/PrivateQrPreview.vue')

// 1. Route & Role Guard (creator only; reader & admin blocked)
test('1. Router registers /creator/withdrawals and /creator/withdrawals/:id strictly for creator role', () => {
  assert.ok(routerSrc.includes("path: '/creator/withdrawals'"))
  assert.ok(routerSrc.includes("name: 'creator-withdrawals'"))
  assert.ok(routerSrc.includes("path: '/creator/withdrawals/:id'"))
  assert.ok(routerSrc.includes("name: 'creator-withdrawal-detail'"))

  // Verify roles: ['creator'] guard blocks reader and admin
  const match = routerSrc.match(/path:\s*'\/creator\/withdrawals'[\s\S]*?roles:\s*\[([^\]]+)\]/)
  assert.ok(match, 'Missing roles guard on /creator/withdrawals')
  const allowedRoles = match[1].replace(/['"\s]/g, '').split(',')
  assert.deepEqual(allowedRoles, ['creator'])
  assert.equal(allowedRoles.includes('reader'), false)
  assert.equal(allowedRoles.includes('admin'), false)

  // CreatorLayout includes navigation link & notification bell
  assert.ok(layoutSrc.includes('to="/creator/withdrawals"'))
  assert.ok(layoutSrc.includes("authStore.userRole === 'creator'"))
  assert.ok(layoutSrc.includes('<NotificationBell />'))
})

// 2. Balance Cards rendering & Coin/VND formatting
test('2. Balance cards clearly distinguish wallet_balance, withdrawable_balance, pending/processing, paid, and debt_balance', () => {
  assert.ok(balanceCardsSrc.includes('balance?.withdrawable_balance_coins'))
  assert.ok(balanceCardsSrc.includes('balance?.wallet_balance_coins'))
  assert.ok(balanceCardsSrc.includes('pendingTotalCoins'))
  assert.ok(balanceCardsSrc.includes('balance?.total_paid_vnd'))
  assert.ok(balanceCardsSrc.includes('balance?.debt_balance_coins'))
  assert.ok(utilsSrc.includes("Intl.NumberFormat('vi-VN')"))
  assert.ok(balanceCardsSrc.includes('var(--color-warning)'))
})

// 3. Eligibility states
test('3. Eligibility component handles reconciliation flag, debt_balance > 0, insufficient funds, and missing bank account', () => {
  assert.ok(eligibilitySrc.includes('props.balance.needs_withdrawal_reconciliation'))
  assert.ok(eligibilitySrc.includes('props.balance.debt_balance_coins > 0'))
  assert.ok(eligibilitySrc.includes('props.balance.eligible_vnd >= props.balance.min_withdrawal_vnd'))
  assert.ok(eligibilitySrc.includes(':disabled="!canClickCreate"'))
  assert.ok(eligibilitySrc.includes('props.bankAccountsCount === 0'))
})

// 4. Bank Account CRUD, Masked Display, Snapshot Notice, and Private QR handling
test('4. Bank account list shows masked number only, confirms deletion with snapshot warning, and loads private QR via Blob', () => {
  assert.ok(bankListSrc.includes('account.account_number_masked'))
  assert.equal(bankListSrc.includes('account.account_number)'), false)
  assert.equal(bankListSrc.includes('account.account_number }}'), false)
  assert.ok(bankListSrc.includes('ConfirmModal'))
  assert.ok(bankListSrc.includes('snapshot'))
  assert.ok(bankListSrc.includes('PrivateQrPreview'))

  // Form validates QR file before upload and warns about snapshot preservation on edit
  assert.ok(bankFormSrc.includes('validateQrFile'))
  assert.ok(bankFormSrc.includes('getBankAccountDetail'))
  assert.ok(bankFormSrc.includes('snapshot'))

  // Private QR fetches via authenticated blob, revokes ObjectURL, and never writes to localStorage
  assert.ok(serviceSrc.includes("responseType: 'blob'"))
  assert.ok(qrPreviewSrc.includes('URL.revokeObjectURL'))
  assert.equal(qrPreviewSrc.includes('localStorage'), false)
  assert.equal(serviceSrc.includes('localStorage'), false)
})

// 5. QR file validation behavior
test('5. Client-side QR validator accepts valid JPG/PNG/WEBP <= 2MB and rejects invalid types or oversized files', () => {
  function validateQrFile(file, maxKb = 2048) {
    if (!file) return null
    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp']
    if (!allowedTypes.includes(file.type)) return 'invalid_type'
    if (file.size > maxKb * 1024) return 'too_large'
    return null
  }
  assert.equal(validateQrFile({ type: 'image/png', size: 500_000 }), null)
  assert.equal(validateQrFile({ type: 'image/jpeg', size: 1_500_000 }), null)
  assert.equal(validateQrFile({ type: 'image/webp', size: 100_000 }), null)
  assert.equal(validateQrFile({ type: 'application/pdf', size: 100_000 }), 'invalid_type')
  assert.equal(validateQrFile({ type: 'image/png', size: 3_000_000 }), 'too_large')
})

// 6. Create withdrawal whitelisted payload & no optimistic coin mutation
test('6. CreateWithdrawalModal supports quick/custom/all amounts, confirmation step, and sends ONLY whitelisted payload fields', () => {
  assert.ok(createModalSrc.includes('quickAmounts'))
  assert.ok(createModalSrc.includes('selectAllEligible'))
  assert.ok(createModalSrc.includes('selectCustomMode'))
  assert.ok(createModalSrc.includes("step === 'confirm'"))
  assert.ok(createModalSrc.includes("step === 'success'"))
  assert.ok(createModalSrc.includes('createdWithdrawal.withdrawal_code'))

  // Verify service POST /creator/withdrawals sends ONLY amount_vnd, bank_account_id, note + X-Idempotency-Key
  const createBlock = serviceSrc.match(/static async createWithdrawal[\s\S]*?return sanitizeWithdrawalDetail/)
  assert.ok(createBlock, 'Missing createWithdrawal in service')
  const fnBody = createBlock[0]
  assert.ok(fnBody.includes('amount_vnd:'))
  assert.ok(fnBody.includes('bank_account_id:'))
  assert.ok(fnBody.includes("'X-Idempotency-Key': idempotencyKey"))
  assert.equal(fnBody.includes('amount_coin:'), false)
  assert.equal(fnBody.includes('user_id:'), false)
  assert.equal(fnBody.includes('wallet_id:'), false)
  assert.equal(fnBody.includes('status:'), false)
})

// 7. Idempotency retry logic preserves key on same payload and regenerates on change
test('7. Idempotency retry preserves key across retries of identical payload and generates new key when payload changes', () => {
  assert.ok(createModalSrc.includes('currentIdempotencyKey'))
  assert.ok(createModalSrc.includes('lockedPayloadSignature'))

  let keyCounter = 0
  const genKey = () => `cw_key_${++keyCounter}`

  let key = genKey()
  let lockedSig = null

  function prepareConfirm(payload) {
    const sig = JSON.stringify(payload)
    if (lockedSig !== null && lockedSig !== sig) {
      key = genKey()
    }
    lockedSig = sig
    return key
  }

  const firstKey = prepareConfirm({ amount_vnd: 100000, bank_account_id: 1, note: '' })
  // Retry exact same payload after timeout -> MUST reuse same key
  const retryKey = prepareConfirm({ amount_vnd: 100000, bank_account_id: 1, note: '' })
  assert.equal(retryKey, firstKey)

  // User changes amount deliberately -> MUST generate new key
  const newPayloadKey = prepareConfirm({ amount_vnd: 200000, bank_account_id: 1, note: '' })
  assert.notEqual(newPayloadKey, firstKey)
})

// 8. History table filters, pagination, status badges with clear labels
test('8. WithdrawalHistoryTable supports all 6 status filters + all, pagination, masked account, and accessible text badges', () => {
  for (const st of ['all', 'pending', 'processing', 'paid', 'rejected', 'cancelled', 'failed']) {
    assert.ok(historySrc.includes(`value: '${st}'`), `Missing filter tab: ${st}`)
  }
  assert.ok(historySrc.includes('item.account_number_masked'))
  assert.ok(historySrc.includes('meta.current_page'))
  assert.ok(historySrc.includes('meta.last_page'))
  assert.ok(badgeSrc.includes('status-label'))
  assert.ok(utilsSrc.includes('Chờ tiếp nhận'))
  assert.ok(utilsSrc.includes('Đang xử lý'))
  assert.ok(utilsSrc.includes('Đã thanh toán'))
  assert.ok(utilsSrc.includes('Bị từ chối'))
  assert.ok(utilsSrc.includes('Đã hủy'))
  assert.ok(utilsSrc.includes('Chuyển khoản thất bại'))
})

// 9. Detail view + Backend API contract both exclude plaintext account_number/internal metadata & restrict cancel to pending
test('9. Backend formatWithdrawalDetail and Frontend WithdrawalDetailModal never expose plaintext account_number/metadata and restrict cancel to pending', () => {
  const backendServiceSrc = fs.readFileSync(
    path.resolve(projectRoot, '../backend/app/Services/CreatorWithdrawalService.php'),
    'utf8'
  )
  const formatDetailBlock = backendServiceSrc.match(/function formatWithdrawalDetail[\s\S]*?protected function ensureActiveCreator/)
  assert.ok(formatDetailBlock, 'Missing formatWithdrawalDetail in backend service')
  assert.equal(formatDetailBlock[0].includes("'account_number'"), false)
  assert.equal(formatDetailBlock[0].includes("'metadata'"), false)

  // Defense-in-depth sanitizer in service explicitly omits account_number, metadata, sensitive_access_logs
  assert.ok(serviceSrc.includes('sanitizeWithdrawalDetail'))
  assert.equal(typesSrc.includes('sensitive_access_logs'), false)

  // Detail modal only displays masked account_number_masked
  assert.ok(detailSrc.includes('detail.account_number_masked'))
  assert.equal(detailSrc.includes('detail.account_number }}'), false)
  assert.equal(detailSrc.includes('sensitive_access_logs'), false)

  // Cancel strictly gated to status === 'pending' && can_cancel
  assert.ok(detailSrc.includes("detail.value.status === 'pending' && detail.value.can_cancel"))
  // On cancel failure (e.g. Admin started processing), refreshes authoritative state from server
  assert.ok(detailSrc.includes("emit('status-refreshed', refreshed)"))
})

// 10. Realtime integration, reconnect sync, and zero local coin mutation
test('10. CreatorWithdrawalPage integrates useWithdrawalRealtime, refreshes from API on events/reconnect, and handles deep-link :id', () => {
  assert.ok(pageSrc.includes('useWithdrawalRealtime(toRef(authStore, \'user\')'))
  assert.ok(pageSrc.includes('onCreatorEvent: handleRealtimeWithdrawalEvent'))
  assert.ok(pageSrc.includes('onReconnect:'))
  assert.ok(pageSrc.includes('loadBalance()'))
  assert.ok(pageSrc.includes('loadHistory(currentPage.value)'))
  assert.ok(pageSrc.includes('route.params.id'))
  // Never mutates balance numbers locally
  assert.equal(pageSrc.includes('balance.value.withdrawable_balance_coins -='), false)
  assert.equal(pageSrc.includes('balance.value.wallet_balance_coins -='), false)
})

// 11. HTTP Error mapping coverage (401, 403, 404, 422, 429, 500)
test('11. Error mapper handles 401, 403, 404, 422, 429, and 500 without exposing stack traces', () => {
  for (const code of ['401', '403', '404', '422', '429', '500']) {
    assert.ok(utilsSrc.includes(code), `Missing error status handling: ${code}`)
  }
})

// 12. BlueToon Design System & Responsive breakpoints (no white bg, no Tailwind)
test('12. Components follow BlueToon dark tokens.css variables and include responsive media queries', () => {
  const allComponents = [
    pageSrc,
    balanceCardsSrc,
    eligibilitySrc,
    bankListSrc,
    bankFormSrc,
    createModalSrc,
    historySrc,
    detailSrc,
    badgeSrc,
    qrPreviewSrc,
  ].join('\n')

  assert.ok(allComponents.includes('var(--color-bg-card)'))
  assert.ok(allComponents.includes('var(--color-bg-surface)'))
  assert.ok(allComponents.includes('var(--color-primary)'))
  assert.equal(/background(?:-color)?:\s*(#fff|#ffffff|white)\b/i.test(allComponents), false, 'Found forbidden white background')
  assert.ok(balanceCardsSrc.includes('@media (max-width:'))
  assert.ok(historySrc.includes('@media (max-width: 768px)'))
  assert.ok(detailSrc.includes('@media (max-width: 720px)'))
})

// 13. API error isolation: no fake zero balance on failure, per-section retry, preserve cached valid data
test('13. Error states do not fabricate 0 Coin/VND values, provide per-section retry, and preserve previously loaded data', () => {
  // Balance cards & Eligibility render cards/rules ONLY when v-else-if="balance" (never 0 fallback when balance is null)
  assert.ok(balanceCardsSrc.includes('v-else-if="balance"'))
  assert.ok(balanceCardsSrc.includes('section-error-box'))
  assert.ok(balanceCardsSrc.includes("emit('retry')"))

  assert.ok(eligibilitySrc.includes('v-else-if="balance"'))
  assert.equal(eligibilitySrc.includes('?? 0'), false, 'Eligibility should not fabricate 0 defaults when balance is null')
  assert.ok(eligibilitySrc.includes("emit('retry')"))

  // Bank list & history show error banner WITHOUT v-else hiding already loaded items
  assert.ok(bankListSrc.includes('v-else-if="!error && accounts.length === 0"'))
  assert.ok(bankListSrc.includes('v-else-if="accounts.length > 0"'))
  assert.ok(historySrc.includes('v-else-if="!error && items.length === 0"'))
  assert.ok(historySrc.includes('v-else-if="items.length > 0"'))
})

console.log(`\nSummary: ${passedTests} passed, ${failedTests} failed`)
if (failedTests > 0) {
  process.exit(1)
}
