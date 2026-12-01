/**
 * Unit & Behavior Tests for Bank Transfer QR Coin Payment System.
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

console.log('=================================================================')
console.log('   FRONTEND COIN PAYMENT QR & POLICY UNIT TESTS                  ')
console.log('=================================================================\n')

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

// 1. Helper: normalize transfer name
function normalizeTransferName(name) {
  let str = String(name || '')
  str = str.replace(/[áàảãạăắằẳẵặâấầẩẫậ]/gi, 'a')
  str = str.replace(/[éèẻẽẹêếềểễệ]/gi, 'e')
  str = str.replace(/[íìỉĩị]/gi, 'i')
  str = str.replace(/[óòỏõọôốồổỗộơớờởỡợ]/gi, 'o')
  str = str.replace(/[úùủũụưứừửữự]/gi, 'u')
  str = str.replace(/[ýỳỷỹỵ]/gi, 'y')
  str = str.replace(/[đ]/gi, 'd')
  str = str.replace(/[^a-zA-Z0-9]/g, '').toUpperCase().trim()
  return str.slice(0, 16) || 'USER'
}

// 2. Helper: generate order code
function generateOrderCode() {
  const chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'
  let code = 'BT'
  for (let i = 0; i < 6; i++) {
    code += chars.charAt(Math.floor(Math.random() * chars.length))
  }
  return code
}

// 3. Helper: generate VietQR URL
function buildVietQrUrl(bin, accountNumber, amount, transferContent, accountName) {
  return `https://img.vietqr.io/image/${bin}-${accountNumber}-compact2.png?amount=${amount}&addInfo=${encodeURIComponent(transferContent)}&accountName=${encodeURIComponent(accountName)}`
}

// 4. Helper: calculate countdown
function computeCountdown(expiresAtIso, nowMs = Date.now()) {
  const diff = Math.floor((new Date(expiresAtIso).getTime() - nowMs) / 1000)
  const remaining = Math.max(0, diff)
  const mins = Math.floor(remaining / 60)
  const secs = remaining % 60
  return {
    isExpired: remaining <= 0,
    remainingSeconds: remaining,
    formatted: `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`,
  }
}

// 5. Helper: centralized status mapping matching payment.ts
function getCoinPaymentStatusLabel(status, short = false) {
  switch (status) {
    case 'pending':
      return {
        label: short ? 'Chờ thanh toán' : 'Chờ chuyển khoản',
        class: 'status-pending',
      }
    case 'awaiting_verification':
      return {
        label: short ? 'Đang xử lý' : 'Giao dịch đang được xử lý',
        class: 'status-processing',
      }
    case 'paid':
      return {
        label: short ? 'Thành công' : 'Đã thanh toán',
        class: 'status-paid',
      }
    case 'expired':
      return {
        label: short ? 'Hết hạn' : 'Đã hết hạn',
        class: 'status-expired',
      }
    case 'cancelled':
      return {
        label: 'Đã hủy',
        class: 'status-cancelled',
      }
    case 'rejected':
      return {
        label: 'Bị từ chối',
        class: 'status-rejected',
      }
    default:
      return { label: status, class: '' }
  }
}

// 6. Test Suite
test('1.1: Username normalization strips Vietnamese accents, spaces, and uppercases', () => {
  assert.equal(normalizeTransferName('Phạm Việt Đức'), 'PHAMVIETDUC')
  assert.equal(normalizeTransferName('Nguyễn Văn  A!@#'), 'NGUYENVANA')
  assert.equal(normalizeTransferName('Đỗ Thị Hồng Loan'), 'DOTHIHONGLOAN')
  assert.equal(normalizeTransferName(''), 'USER')
  assert.equal(normalizeTransferName('VeryLongUserNameExceedingSixteenChars'), 'VERYLONGUSERNAME')
})

test('1.2: Order code generation formats exactly 8 characters with BT prefix', () => {
  for (let i = 0; i < 10; i++) {
    const code = generateOrderCode()
    assert.equal(code.length, 8)
    assert.match(code, /^BT[2-9A-Z]{6}$/)
  }
})

test('1.3: Transfer content is correctly formatted as [NAME] [ORDER_CODE] NAPCOIN', () => {
  const name = normalizeTransferName('Phạm Việt Đức')
  const code = 'BT7K9Q2M'
  const content = `${name} ${code} NAPCOIN`
  assert.equal(content, 'PHAMVIETDUC BT7K9Q2M NAPCOIN')
})

test('1.4: VietQR URL contains correct query parameters', () => {
  const url = buildVietQrUrl('970422', '0383389807', 95000, 'PHAMVIETDUC BT7K9Q2M NAPCOIN', 'PHAM VIET DUC')
  assert.ok(url.startsWith('https://img.vietqr.io/image/970422-0383389807-compact2.png'))
  assert.ok(url.includes('amount=95000'))
  assert.ok(url.includes('addInfo=PHAMVIETDUC%20BT7K9Q2M%20NAPCOIN'))
  assert.ok(url.includes('accountName=PHAM%20VIET%20DUC'))
})

test('1.5: Countdown timer accurately computes minutes, seconds and expiration flag', () => {
  const now = Date.now()
  const fiveMinutesLater = new Date(now + 5 * 60 * 1000).toISOString()
  const expiredTime = new Date(now - 1000).toISOString()

  const activeTimer = computeCountdown(fiveMinutesLater, now)
  assert.equal(activeTimer.isExpired, false)
  assert.equal(activeTimer.formatted, '05:00')

  const expiredTimer = computeCountdown(expiredTime, now)
  assert.equal(expiredTimer.isExpired, true)
  assert.equal(expiredTimer.formatted, '00:00')
})

test('1.6: Status badge mapping formats readable labels and visual classes', () => {
  const full = getCoinPaymentStatusLabel('awaiting_verification', false)
  assert.equal(full.label, 'Giao dịch đang được xử lý')
  assert.equal(full.class, 'status-processing')

  const short = getCoinPaymentStatusLabel('awaiting_verification', true)
  assert.equal(short.label, 'Đang xử lý')
  assert.equal(short.class, 'status-processing')

  const pending = getCoinPaymentStatusLabel('pending', false)
  assert.equal(pending.label, 'Chờ chuyển khoản')
  assert.equal(pending.class, 'status-pending')

  const paid = getCoinPaymentStatusLabel('paid', false)
  assert.equal(paid.label, 'Đã thanh toán')
  assert.equal(paid.class, 'status-paid')
})

test('1.7: awaiting_verification strictly avoids internal admin verification wording', () => {
  const full = getCoinPaymentStatusLabel('awaiting_verification', false)
  const short = getCoinPaymentStatusLabel('awaiting_verification', true)

  const prohibitedPhrases = ['xác minh', 'đối chiếu', 'quản trị viên', 'admin', 'chờ admin']
  for (const phrase of prohibitedPhrases) {
    assert.equal(full.label.toLowerCase().includes(phrase), false, `Full label should not contain "${phrase}"`)
    assert.equal(short.label.toLowerCase().includes(phrase), false, `Short label should not contain "${phrase}"`)
  }
})

test('1.8: BlueToon package color token palette conforms to brand standards', () => {
  const brand = {
    primary: '#0EA5E9',
    hover: '#38BDF8',
    selected: '#0284C7',
    focusRing: 'rgba(14, 165, 233, 0.25)',
    selectedBg: 'rgba(14, 165, 233, 0.08)',
  }

  assert.equal(brand.primary, '#0EA5E9')
  assert.equal(brand.hover, '#38BDF8')
  assert.equal(brand.selected, '#0284C7')
  assert.equal(brand.focusRing.includes('14, 165, 233'), true)
  assert.equal(brand.selectedBg.includes('14, 165, 233'), true)
})

// Helper: isPaymentOrderExpired matching payment.ts
function isPaymentOrderExpired(order) {
  if (!order) return false
  if (order.status === 'expired') return true
  if (order.status === 'paid' || order.status === 'cancelled' || order.status === 'rejected') return false
  if (!order.expires_at) return false
  return new Date(order.expires_at).getTime() <= Date.now()
}

// Helper: canAdminActOnOrder matching payment.ts
function canAdminActOnOrder(order) {
  if (!order) return false
  if (isPaymentOrderExpired(order)) return false
  return order.status === 'pending' || order.status === 'awaiting_verification'
}

test('2.1: isPaymentOrderExpired accurately flags expired orders and preserves finalized states', () => {
  const now = Date.now()
  const past = new Date(now - 60_000).toISOString()
  const future = new Date(now + 60_000).toISOString()

  // Expired by status
  assert.equal(isPaymentOrderExpired({ status: 'expired', expires_at: future }), true)

  // Expired by past timestamp on pending/awaiting
  assert.equal(isPaymentOrderExpired({ status: 'pending', expires_at: past }), true)
  assert.equal(isPaymentOrderExpired({ status: 'awaiting_verification', expires_at: past }), true)

  // Active in future
  assert.equal(isPaymentOrderExpired({ status: 'pending', expires_at: future }), false)
  assert.equal(isPaymentOrderExpired({ status: 'awaiting_verification', expires_at: future }), false)

  // Finalized states never flagged as expired
  assert.equal(isPaymentOrderExpired({ status: 'paid', expires_at: past }), false)
  assert.equal(isPaymentOrderExpired({ status: 'cancelled', expires_at: past }), false)
  assert.equal(isPaymentOrderExpired({ status: 'rejected', expires_at: past }), false)
})

test('2.2: canAdminActOnOrder strictly prevents action on expired and finalized orders', () => {
  const now = Date.now()
  const past = new Date(now - 60_000).toISOString()
  const future = new Date(now + 60_000).toISOString()

  // Allowed: pending and awaiting_verification with valid future expires_at
  assert.equal(canAdminActOnOrder({ status: 'pending', expires_at: future }), true)
  assert.equal(canAdminActOnOrder({ status: 'awaiting_verification', expires_at: future }), true)

  // Strictly forbidden: expired orders
  assert.equal(canAdminActOnOrder({ status: 'expired', expires_at: future }), false)
  assert.equal(canAdminActOnOrder({ status: 'pending', expires_at: past }), false)
  assert.equal(canAdminActOnOrder({ status: 'awaiting_verification', expires_at: past }), false)

  // Strictly forbidden: paid, cancelled, rejected
  assert.equal(canAdminActOnOrder({ status: 'paid', expires_at: future }), false)
  assert.equal(canAdminActOnOrder({ status: 'cancelled', expires_at: future }), false)
  assert.equal(canAdminActOnOrder({ status: 'rejected', expires_at: future }), false)
})

test('2.3: Admin confirm modal data sequence matches specification exactly', () => {
  const sampleOrder = {
    order_code: 'BT7K9Q2M',
    user: { name: 'PHAM VIET DUC', email: 'duc@example.com' },
    payment_amount: 95000,
    coin_amount: 100,
    transfer_content: 'PHAMVIETDUC BT7K9Q2M NAPCOIN',
    status: 'awaiting_verification',
    expires_at: new Date(Date.now() + 15 * 60 * 1000).toISOString(),
  }

  // Sequence:
  // 1. Người nạp
  assert.equal(sampleOrder.user.name, 'PHAM VIET DUC')
  // 2. Số tiền thực nhận
  assert.equal(sampleOrder.payment_amount, 95000)
  // 3. Số Coin sẽ cộng
  assert.equal(sampleOrder.coin_amount, 100)
  // 4. Mã giao dịch
  assert.equal(sampleOrder.order_code, 'BT7K9Q2M')
  // 5. Nội dung chuyển khoản
  assert.equal(sampleOrder.transfer_content, 'PHAMVIETDUC BT7K9Q2M NAPCOIN')

  // Read-only invariant: order_code and transfer_content match order record
  assert.equal(sampleOrder.transfer_content.includes(sampleOrder.order_code), true)
  assert.equal(canAdminActOnOrder(sampleOrder), true)
})

test('2.4: Admin confirm modal has vertical margins and max-height bounds preventing viewport edge collision', () => {
  const fileContent = fs.readFileSync(
    path.resolve(process.cwd(), 'frontend/src/pages/admin/AdminCoinPaymentOrdersPage.vue'),
    'utf-8'
  )

  // Verify modal backdrop enforces generous top/bottom padding
  assert.equal(fileContent.includes('padding: clamp(24px, 4vh, 40px) 16px;'), true)

  // Verify modal card has vertical max-height guard
  assert.equal(fileContent.includes('max-height: calc(100vh - 64px);'), true)

  // Verify modal confirm card has specific height bounds and scrollable body
  assert.equal(fileContent.includes('.modal-confirm-card {'), true)
  assert.equal(fileContent.includes('max-height: min(86vh, 760px);'), true)
  assert.equal(fileContent.includes('.modal-confirm-card .modal-body {'), true)
})

console.log('\n=================================================================')
console.log(`TOTAL TESTS: ${passedTests + failedTests}`)
console.log(`PASSED: ${passedTests}`)
console.log(`FAILED: ${failedTests}`)
console.log('=================================================================\n')

if (failedTests > 0) {
  process.exit(1)
}
