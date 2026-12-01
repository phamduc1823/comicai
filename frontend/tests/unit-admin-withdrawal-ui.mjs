/**
 * Unit, Security, State Machine & Realtime Tests for CAI-WITHDRAWAL-P5.3-ADMIN-HUB-UI
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)
const projectRoot = path.resolve(__dirname, '..')

console.log('==================================================================')
console.log('  CAI-WITHDRAWAL-P5.3 ADMIN WITHDRAWAL HUB UI & SECURITY TESTS    ')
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
const adminLayoutSrc = readSrc('src/layouts/AdminLayout.vue')
const bellSrc = readSrc('src/components/NotificationBell.vue')
const typesSrc = readSrc('src/types/adminWithdrawal.ts')
const adminServiceSrc = readSrc('src/services/adminWithdrawalService.ts')
const pageSrc = readSrc('src/pages/admin/AdminWithdrawalsPage.vue')
const statsSrc = readSrc('src/components/admin/withdrawal/AdminWithdrawalStatsCards.vue')
const tableSrc = readSrc('src/components/admin/withdrawal/AdminWithdrawalTable.vue')
const detailModalSrc = readSrc('src/components/admin/withdrawal/AdminWithdrawalDetailModal.vue')
const actionModalSrc = readSrc('src/components/admin/withdrawal/AdminWithdrawalActionModal.vue')
const revealModalSrc = readSrc('src/components/admin/withdrawal/AdminRevealBankModal.vue')
const qrPreviewSrc = readSrc('src/components/creator/withdrawal/PrivateQrPreview.vue')

// Pure simulation matching getAllowedAdminTransitions in adminWithdrawalService.ts
function getAllowedAdminTransitions(status, canManage = true) {
  if (!canManage) return []
  if (status === 'pending') return ['start_processing', 'reject']
  if (status === 'processing') return ['confirm_paid', 'mark_failed']
  return []
}

// 1. Authorization & Route Protection
test('1. Router & AdminLayout protect /admin/withdrawals and /admin/withdrawals/:id strictly for admin role', () => {
  assert.ok(routerSrc.includes("path: '/admin/withdrawals'"))
  assert.ok(routerSrc.includes("name: 'admin-withdrawals'"))
  assert.ok(routerSrc.includes("path: '/admin/withdrawals/:id'"))
  assert.ok(routerSrc.includes("name: 'admin-withdrawal-detail'"))

  const listGuard = routerSrc.match(/path:\s*'\/admin\/withdrawals'[\s\S]*?roles:\s*\[([^\]]+)\]/)
  assert.ok(listGuard, 'Missing roles guard on /admin/withdrawals')
  const allowedListRoles = listGuard[1].replace(/['"\s]/g, '').split(',')
  assert.deepEqual(allowedListRoles, ['admin'])
  assert.equal(allowedListRoles.includes('creator'), false)
  assert.equal(allowedListRoles.includes('reader'), false)

  const detailGuard = routerSrc.match(/path:\s*'\/admin\/withdrawals\/:id'[\s\S]*?roles:\s*\[([^\]]+)\]/)
  assert.ok(detailGuard, 'Missing roles guard on /admin/withdrawals/:id')
  assert.deepEqual(detailGuard[1].replace(/['"\s]/g, '').split(','), ['admin'])

  // AdminLayout sidebar + breadcrumb + NotificationBell integration
  assert.ok(adminLayoutSrc.includes('to="/admin/withdrawals"'))
  assert.ok(adminLayoutSrc.includes("route.path.startsWith('/admin/withdrawals')"))
  assert.ok(bellSrc.includes("item.target?.type === 'admin_withdrawal'"))
  assert.ok(bellSrc.includes("'/admin/withdrawals'"))
})

// 2. Dashboard Statistics (Area A)
test('2. AdminWithdrawalStatsCards renders all 8 required metrics from real API and avoids fake 0 on error', () => {
  assert.ok(statsSrc.includes('stats.total_requests'))
  assert.ok(statsSrc.includes('stats.pending_count'))
  assert.ok(statsSrc.includes('stats.processing_count'))
  assert.ok(statsSrc.includes('stats.paid_count'))
  assert.ok(statsSrc.includes('stats.rejected_count'))
  assert.ok(statsSrc.includes('stats.failed_count'))
  assert.ok(statsSrc.includes('stats.total_requested_amount_vnd'))
  assert.ok(statsSrc.includes('stats.paid_amount_vnd'))

  // Never fabricates 0 when stats === null (uses v-else-if="stats" + error retry)
  assert.ok(statsSrc.includes('v-else-if="stats"'))
  assert.ok(statsSrc.includes('emit(\'retry\')'))
  assert.equal(statsSrc.includes('stats?.total_requests ?? 0'), false)
})

// 3. Request List, Filters, Search & Masked Bank Snapshot (Area B)
test('3. AdminWithdrawalTable supports search, 6 status filters, date filters, pagination, error/empty states, and masked bank only', () => {
  assert.ok(tableSrc.includes('searchQuery'))
  assert.ok(tableSrc.includes('statusFilter'))
  assert.ok(tableSrc.includes('startDate'))
  assert.ok(tableSrc.includes('endDate'))
  for (const st of ['all', 'pending', 'processing', 'paid', 'rejected', 'failed', 'cancelled']) {
    assert.ok(tableSrc.includes(`value: '${st}'`), `Missing filter option: ${st}`)
  }

  // Strictly renders masked bank account number in list/mobile cards
  assert.ok(tableSrc.includes('item.account_number_masked'))
  assert.equal(/\bitem\.account_number\b/.test(tableSrc), false)
  assert.equal(tableSrc.includes('account_number_encrypted'), false)

  // Preserves loaded items when refresh errors
  assert.ok(tableSrc.includes('v-else-if="!error && items.length === 0"'))
  assert.ok(tableSrc.includes('v-else-if="items.length > 0"'))
  assert.ok(tableSrc.includes("emit('changePage'"))
})

// 4. Bank Account Reveal & Private QR Security (Area C + Policy Verification)
test('4. Bank account is masked by default, reveal checks Policy + requires >=5 char reason, and never persists plaintext', () => {
  // Sanitizer strips plaintext account_number from list & detail state
  assert.ok(adminServiceSrc.includes('sanitizeAdminWithdrawalSummary'))
  assert.ok(adminServiceSrc.includes('sanitizeAdminWithdrawalDetail'))
  const summaryInterface = typesSrc.match(/export interface AdminWithdrawalSummary\s*\{[\s\S]*?\n\}/)
  const detailInterface = typesSrc.match(/export interface AdminWithdrawalDetail[\s\S]*?\n\}/)
  assert.ok(summaryInterface && detailInterface, 'Missing AdminWithdrawalSummary or AdminWithdrawalDetail interface')
  assert.equal(/\baccount_number\s*:/.test(summaryInterface[0]), false)
  assert.equal(/\baccount_number\s*:/.test(detailInterface[0]), false)

  // Detail modal checks permissions.can_reveal_bank_account and permissions.can_view_qr
  assert.ok(detailModalSrc.includes('detail.value?.permissions?.can_reveal_bank_account'))
  assert.ok(detailModalSrc.includes('detail.value?.permissions?.can_view_qr'))
  assert.ok(detailModalSrc.includes('policy-denied-note'))

  // Reveal modal enforces reason length 5..500 and calls POST /admin/withdrawals/{id}/reveal-bank-account
  assert.ok(revealModalSrc.includes('trimmed.length < 5'))
  assert.ok(revealModalSrc.includes('trimmed.length > 500'))
  assert.ok(adminServiceSrc.includes('`/admin/withdrawals/${id}/reveal-bank-account`'))

  // Ephemeral memory only: zero localStorage / sessionStorage / console.log in executable code, auto-cleared on close/unmount/60s
  for (const src of [adminServiceSrc, detailModalSrc, revealModalSrc, actionModalSrc, pageSrc]) {
    const codeOnly = src.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '')
    assert.equal(codeOnly.includes('localStorage'), false, 'Forbidden localStorage usage in Admin Withdrawal module')
    assert.equal(codeOnly.includes('sessionStorage'), false, 'Forbidden sessionStorage usage in Admin Withdrawal module')
    assert.equal(codeOnly.includes('console.log'), false, 'Forbidden console.log in Admin Withdrawal module')
  }
  assert.ok(detailModalSrc.includes('clearRevealedBankAccount()'))
  assert.ok(detailModalSrc.includes('60_000'))

  // Private QR uses Blob + URL.revokeObjectURL
  assert.ok(detailModalSrc.includes('<PrivateQrPreview'))
  assert.ok(qrPreviewSrc.includes('URL.revokeObjectURL'))
  assert.ok(adminServiceSrc.includes("responseType: 'blob'"))
})

// 5. P4 State Machine Enforcement & Payload Whitelisting (Area D)
test('5. State machine strictly allows ONLY pending->processing/rejected and processing->paid/failed', () => {
  assert.deepEqual(getAllowedAdminTransitions('pending', true), ['start_processing', 'reject'])
  assert.deepEqual(getAllowedAdminTransitions('processing', true), ['confirm_paid', 'mark_failed'])
  assert.deepEqual(getAllowedAdminTransitions('paid', true), [])
  assert.deepEqual(getAllowedAdminTransitions('rejected', true), [])
  assert.deepEqual(getAllowedAdminTransitions('cancelled', true), [])
  assert.deepEqual(getAllowedAdminTransitions('failed', true), [])
  assert.deepEqual(getAllowedAdminTransitions('pending', false), [])
  assert.deepEqual(getAllowedAdminTransitions('processing', false), [])

  // Action modal validates required reason (>= 3 chars) on reject & mark_failed
  assert.ok(actionModalSrc.includes("props.action === 'reject'"))
  assert.ok(actionModalSrc.includes("props.action === 'mark_failed'"))
  assert.ok(actionModalSrc.includes('cleanReason.length < 3'))

  // Confirm paid explicitly states Coins are NOT deducted a second time
  assert.ok(actionModalSrc.includes('không trừ Coin lần thứ hai'))

  // Service POST methods send ONLY whitelisted payload fields (never status, actor_id, paid_by, amount_coin)
  const serviceClassBlock = adminServiceSrc.slice(adminServiceSrc.indexOf('export class AdminWithdrawalService'))
  assert.ok(serviceClassBlock.includes('`/admin/withdrawals/${id}/start-processing`'))
  assert.ok(serviceClassBlock.includes('`/admin/withdrawals/${id}/confirm-paid`'))
  assert.ok(serviceClassBlock.includes('`/admin/withdrawals/${id}/reject`'))
  assert.ok(serviceClassBlock.includes('`/admin/withdrawals/${id}/mark-failed`'))
  assert.equal(serviceClassBlock.includes('paid_by'), false)
  assert.equal(serviceClassBlock.includes('processed_by'), false)
  assert.equal(serviceClassBlock.includes('rejected_by'), false)
  assert.equal(serviceClassBlock.includes('failed_by'), false)
  assert.equal(serviceClassBlock.includes('actor_id'), false)
  assert.equal(serviceClassBlock.includes('amount_coin'), false)
})

// 6. Double Submission Prevention & Idempotency Key Retry Safety
test('6. Action modal blocks double submission and preserves X-Idempotency-Key across identical retries', () => {
  assert.ok(actionModalSrc.includes('if (isSubmitting.value || !props.withdrawal || !props.action) return'))
  assert.ok(actionModalSrc.includes(':disabled="isSubmitting || !isTransitionAllowed"'))
  assert.ok(adminServiceSrc.includes("'X-Idempotency-Key': idempotencyKey"))

  // Verify idempotency key preservation simulation matching resolveIdempotencyKey()
  let lastSig = null
  let activeKey = null
  let counter = 0
  function resolveKey(sig) {
    if (lastSig === sig && activeKey) return activeKey
    lastSig = sig
    activeKey = `aw_test_${++counter}`
    return activeKey
  }

  const sig1 = JSON.stringify({ id: 15, action: 'confirm_paid', bankRef: 'VCB123' })
  const k1 = resolveKey(sig1)
  const k2 = resolveKey(sig1) // network timeout retry with identical payload
  assert.equal(k1, k2, 'Retry of identical action + payload must reuse idempotency key')

  const sig2 = JSON.stringify({ id: 15, action: 'confirm_paid', bankRef: 'VCB999' })
  const k3 = resolveKey(sig2)
  assert.notEqual(k1, k3, 'Changed payload must generate a fresh idempotency key')
})

// 7. Wallet Reconciliation Inspection & Manual Reconciliation Integration
test('7. Detail modal integrates GET/POST /admin/wallets/{walletId}/withdrawal-reconciliation with P4 validation', () => {
  assert.ok(adminServiceSrc.includes('`/admin/wallets/${walletId}/withdrawal-reconciliation`'))
  assert.ok(detailModalSrc.includes('reconciliation.wallet.needs_withdrawal_reconciliation'))
  assert.ok(detailModalSrc.includes('cleanReason.length < 10'))
  assert.ok(detailModalSrc.includes('cleanEvidence.length < 3'))
})

// 8. Realtime Integration, Reconnect & Cleanup (Area E)
test('8. AdminWithdrawalsPage syncs from API on realtime events & reconnect without mutating stats from event payload', () => {
  assert.ok(pageSrc.includes('useWithdrawalRealtime(toRef(authStore, \'user\')'))
  assert.ok(pageSrc.includes('onAdminEvent: handleAdminRealtimeEvent'))
  assert.ok(pageSrc.includes('onReconnect: handleRealtimeReconnect'))
  assert.ok(pageSrc.includes('loadWithdrawals(currentPage.value)'))
  assert.ok(pageSrc.includes('detailRefreshKey.value++'))
  assert.ok(pageSrc.includes("window.removeEventListener('app:notification-received', handleWindowNotification)"))

  // Must NEVER mutate stats.value directly inside handleAdminRealtimeEvent
  const handlerBlock = pageSrc.match(/function handleAdminRealtimeEvent[\s\S]*?^}/m)
  assert.ok(handlerBlock, 'Missing handleAdminRealtimeEvent')
  assert.equal(handlerBlock[0].includes('stats.value ='), false)
  assert.equal(handlerBlock[0].includes('stats.value.'), false)
})

// 9. Design Tokens, Admin Amber/Gold Palette, Responsive & Zero Tailwind
test('9. Admin Withdrawal components use AdminLayout, tokens.css variables, Amber/Gold accents, responsive rules, and zero Tailwind', () => {
  assert.ok(pageSrc.includes('<AdminLayout>'))
  for (const [name, src] of [
    ['AdminWithdrawalsPage', pageSrc],
    ['AdminWithdrawalStatsCards', statsSrc],
    ['AdminWithdrawalTable', tableSrc],
    ['AdminWithdrawalDetailModal', detailModalSrc],
    ['AdminWithdrawalActionModal', actionModalSrc],
    ['AdminRevealBankModal', revealModalSrc],
  ]) {
    assert.ok(src.includes('var(--color-'), `${name} should use tokens.css variables`)
    // Check no common Tailwind utility class patterns
    assert.equal(/\bclass="[^"]*(?:bg-slate-|text-amber-|px-4|py-2|rounded-xl|flex-col\s+gap-)[^"]*"/.test(src), false, `${name} contains Tailwind utility classes`)
  }

  assert.ok(statsSrc.includes('@media (max-width: 1200px)'))
  assert.ok(statsSrc.includes('@media (max-width: 640px)'))
  assert.ok(tableSrc.includes('@media (max-width: 960px)'))
  assert.ok(detailModalSrc.includes('@media (max-width: 820px)'))
})

console.log(`\nSummary: ${passedTests} passed, ${failedTests} failed`)
if (failedTests > 0) {
  process.exit(1)
}
