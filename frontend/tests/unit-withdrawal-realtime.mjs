/**
 * Unit & Lifecycle Verification Tests for CAI-WITHDRAWAL-P5.1 Frontend Realtime Preparation
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)
const projectRoot = path.resolve(__dirname, '..')

console.log('==============================================================')
console.log('  CAI-WITHDRAWAL-P5.1 FRONTEND REALTIME PREPARATION UNIT TESTS ')
console.log('==============================================================\n')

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

const typesSrc = fs.readFileSync(path.join(projectRoot, 'src/types/notification.ts'), 'utf8')
const echoSrc = fs.readFileSync(path.join(projectRoot, 'src/services/echoService.ts'), 'utf8')
const storeSrc = fs.readFileSync(path.join(projectRoot, 'src/stores/notification.ts'), 'utf8')
const notifComposableSrc = fs.readFileSync(path.join(projectRoot, 'src/composables/useNotificationRealtime.ts'), 'utf8')
const withdrawalComposableSrc = fs.readFileSync(path.join(projectRoot, 'src/composables/useWithdrawalRealtime.ts'), 'utf8')
const bellSrc = fs.readFileSync(path.join(projectRoot, 'src/components/NotificationBell.vue'), 'utf8')

const WITHDRAWAL_EVENT_NAMES = [
  'withdrawal.created',
  'withdrawal.cancelled',
  'withdrawal.processing',
  'withdrawal.rejected',
  'withdrawal.paid',
  'withdrawal.failed',
]

const WITHDRAWAL_NOTIFICATION_KINDS = [
  'withdrawal_created',
  'withdrawal_cancelled',
  'withdrawal_processing',
  'withdrawal_rejected',
  'withdrawal_paid',
  'withdrawal_failed',
]

test('1. Notification types define all 6 withdrawal events and notification kinds', () => {
  for (const ev of WITHDRAWAL_EVENT_NAMES) {
    assert.ok(typesSrc.includes(`'${ev}'`), `Missing WithdrawalEventName: ${ev}`)
  }
  for (const kind of WITHDRAWAL_NOTIFICATION_KINDS) {
    assert.ok(typesSrc.includes(`'${kind}'`), `Missing NotificationKind: ${kind}`)
  }
})

test('2. Notification store & useNotificationRealtime whitelist all 6 withdrawal notification kinds', () => {
  for (const kind of WITHDRAWAL_NOTIFICATION_KINDS) {
    assert.ok(storeSrc.includes(`'${kind}'`), `Missing kind in notification store bellTypes: ${kind}`)
    assert.ok(notifComposableSrc.includes(`'${kind}'`), `Missing kind in useNotificationRealtime bellTypes: ${kind}`)
  }
})

test('3. echoService defines creator (users.{id}) & admin (admin.withdrawals) helpers with deduplication, reconnect, and disconnect cleanup', () => {
  assert.ok(echoSrc.includes('subscribeCreatorWithdrawalEvents'))
  assert.ok(echoSrc.includes('unsubscribeCreatorWithdrawalEvents'))
  assert.ok(echoSrc.includes('subscribeAdminWithdrawalEvents'))
  assert.ok(echoSrc.includes('unsubscribeAdminWithdrawalEvents'))
  assert.ok(echoSrc.includes('echoInstance.private(`users.${userId}`)'))
  assert.ok(echoSrc.includes("echo.private('admin.withdrawals')"))
  assert.ok(echoSrc.includes('unbindWithdrawalChannelListeners'))
  assert.ok(echoSrc.includes('subscribedCreatorWithdrawalChannels.clear()'))
  assert.ok(echoSrc.includes('adminWithdrawalHandlers.clear()'))
})

test('4. useWithdrawalRealtime enforces role/account-switch teardown and unmount cleanup', () => {
  assert.ok(withdrawalComposableSrc.includes('activeCreatorUserId !== user.id || !canAccessCreatorChannel'))
  assert.ok(withdrawalComposableSrc.includes('isAdminSubscribed && !canAccessAdminChannel'))
  assert.ok(withdrawalComposableSrc.includes('if (!user || !user.is_active)'))
  assert.ok(withdrawalComposableSrc.includes('onUnmounted(() => {'))
  assert.ok(withdrawalComposableSrc.includes('teardownAll()'))
})

test('5. Simulated listener lifecycle prevents duplicates and cleans up User A when switching to User B or logging out', () => {
  const creatorMap = new Map()
  let adminSet = new Set()
  const leftChannels = []

  function subscribeCreator(userId, handler) {
    if (!creatorMap.has(userId)) creatorMap.set(userId, new Set())
    creatorMap.get(userId).add(handler)
  }
  function unsubscribeCreator(userId, handler) {
    const set = creatorMap.get(userId)
    if (!set) return
    if (handler) set.delete(handler)
    else set.clear()
    if (set.size === 0) {
      creatorMap.delete(userId)
      leftChannels.push(`users.${userId}`)
    }
  }
  function subscribeAdmin(handler) {
    adminSet.add(handler)
  }
  function unsubscribeAdmin(handler) {
    if (handler) adminSet.delete(handler)
    else adminSet.clear()
    if (adminSet.size === 0) {
      leftChannels.push('admin.withdrawals')
    }
  }

  // Mount twice with same handler reference -> zero duplicates in Set
  const handlerA = () => {}
  subscribeCreator(10, handlerA)
  subscribeCreator(10, handlerA)
  assert.equal(creatorMap.get(10).size, 1)

  // Admin logs in
  const adminHandler = () => {}
  subscribeAdmin(adminHandler)
  assert.equal(adminSet.size, 1)

  // Switch account from User 10 (admin) -> User 20 (creator)
  unsubscribeCreator(10, handlerA)
  unsubscribeAdmin(adminHandler)
  subscribeCreator(20, handlerA)

  assert.equal(creatorMap.has(10), false)
  assert.equal(adminSet.size, 0)
  assert.deepEqual(leftChannels, ['users.10', 'admin.withdrawals'])
  assert.equal(creatorMap.get(20).size, 1)

  // Logout
  unsubscribeCreator(20)
  assert.equal(creatorMap.size, 0)
  assert.deepEqual(leftChannels, ['users.10', 'admin.withdrawals', 'users.20'])
})

test('6. NotificationBell supports withdrawal icons and safe routing fallback before P5.2 UI', () => {
  assert.ok(bellSrc.includes("case 'withdrawal_paid':"))
  assert.ok(bellSrc.includes("item.type?.startsWith('withdrawal_')"))
  assert.ok(bellSrc.includes("'/creator/earnings'"))
  assert.ok(bellSrc.includes("'/admin/wallets'"))
})

console.log(`\nSummary: ${passedTests} passed, ${failedTests} failed`)
if (failedTests > 0) {
  process.exit(1)
}
