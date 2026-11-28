import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

test('1. CreatorEarningsService implements endpoints correctly', () => {
  const servicePath = path.resolve('frontend/src/services/creatorEarningsService.ts')
  const content = fs.readFileSync(servicePath, 'utf-8')

  assert.ok(content.includes("'/creator/earnings/summary'"), 'Must call /creator/earnings/summary')
  assert.ok(content.includes("'/creator/earnings/transactions'"), 'Must call /creator/earnings/transactions')
  assert.ok(content.includes("'/creator/earnings/debts'"), 'Must call /creator/earnings/debts')
  assert.ok(content.includes("'/creator/earnings/sales'"), 'Must call /creator/earnings/sales')
})

test('2. CreatorEarningsPage renders 6 financial overview metric cards', () => {
  const pagePath = path.resolve('frontend/src/pages/creator/CreatorEarningsPage.vue')
  const content = fs.readFileSync(pagePath, 'utf-8')

  // Overview metric cards
  assert.ok(content.includes('Doanh thu Creator gộp'), 'Must display Gross Creator Revenue card')
  assert.ok(content.includes('Doanh thu đã thu hồi'), 'Must display Refunded Clawback card')
  assert.ok(content.includes('Doanh thu thực nhận ròng'), 'Must display Net Creator Revenue card')
  assert.ok(content.includes('Coin khả dụng trong ví'), 'Must display Available Wallet Balance card')
  assert.ok(content.includes('Nợ Creator hiện tại'), 'Must display Outstanding Debt card')
  assert.ok(content.includes('Nợ đã được thu hồi'), 'Must display Debt Recovered card')

  // Check binding to summary metrics
  assert.ok(content.includes('summary?.gross_creator_revenue'), 'Must bind gross_creator_revenue')
  assert.ok(content.includes('summary?.refunded_creator_revenue'), 'Must bind refunded_creator_revenue')
  assert.ok(content.includes('summary?.net_creator_revenue'), 'Must bind net_creator_revenue')
  assert.ok(content.includes('summary?.wallet_balance'), 'Must bind wallet_balance')
  assert.ok(content.includes('summary?.current_debt'), 'Must bind current_debt')
  assert.ok(content.includes('summary?.total_debt_recovered'), 'Must bind total_debt_recovered')
})

test('3. CreatorEarningsPage provides date range filter presets and custom date selection', () => {
  const pagePath = path.resolve('frontend/src/pages/creator/CreatorEarningsPage.vue')
  const content = fs.readFileSync(pagePath, 'utf-8')

  assert.ok(content.includes("handlePresetChange('all')"), 'Must have "all" preset')
  assert.ok(content.includes("handlePresetChange('7days')"), 'Must have "7days" preset')
  assert.ok(content.includes("handlePresetChange('30days')"), 'Must have "30days" preset')
  assert.ok(content.includes("handlePresetChange('90days')"), 'Must have "90days" preset')
  assert.ok(content.includes("handlePresetChange('custom')"), 'Must have "custom" preset')
  assert.ok(content.includes('v-model="customStartDate"'), 'Must have custom start date model')
  assert.ok(content.includes('v-model="customEndDate"'), 'Must have custom end date model')
  assert.ok(content.includes('applyCustomDateFilter'), 'Must have apply custom date filter method')
})

test('4. CreatorEarningsPage contains 3 dedicated tabs with loading, empty, and pagination states', () => {
  const pagePath = path.resolve('frontend/src/pages/creator/CreatorEarningsPage.vue')
  const content = fs.readFileSync(pagePath, 'utf-8')

  // Tabs
  assert.ok(content.includes("activeTab = 'sales'"), 'Must have sales tab')
  assert.ok(content.includes("activeTab = 'transactions'"), 'Must have transactions tab')
  assert.ok(content.includes("activeTab = 'debts'"), 'Must have debts tab')

  // Loading states
  assert.ok(content.includes('isSalesLoading'), 'Must have sales loading state')
  assert.ok(content.includes('isTransactionsLoading'), 'Must have transactions loading state')
  assert.ok(content.includes('isDebtsLoading'), 'Must have debts loading state')

  // Empty states
  assert.ok(content.includes('Chưa có lượt mua truyện VIP nào'), 'Must have sales empty state')
  assert.ok(content.includes('Chưa có giao dịch doanh thu nào'), 'Must have transactions empty state')
  assert.ok(content.includes('Không có ghi nhận nợ tài chính nào'), 'Must have debts empty state')

  // Pagination
  assert.ok(content.includes('pagination-bar'), 'Must render pagination controls')
  assert.ok(content.includes('page-indicator'), 'Must render current page indicator')
})

test('5. CreatorEarningsPage protects Reader privacy and does not expose Platform share', () => {
  const pagePath = path.resolve('frontend/src/pages/creator/CreatorEarningsPage.vue')
  const content = fs.readFileSync(pagePath, 'utf-8')

  // Safe reader display
  assert.ok(content.includes('item.reader.name'), 'Must display safe reader name')
  assert.ok(!content.includes('item.reader.email'), 'Must NOT display reader email')
  assert.ok(!content.includes('item.reader.phone'), 'Must NOT display reader phone')

  // No platform share
  assert.ok(!content.includes('platform_amount'), 'Must NOT display platform_amount')
  assert.ok(!content.includes('platform_reversal_amount'), 'Must NOT display platform_reversal_amount')
})

test('6. CreatorLayout and router include Creator Earnings link and route', () => {
  const layoutPath = path.resolve('frontend/src/layouts/CreatorLayout.vue')
  const layoutContent = fs.readFileSync(layoutPath, 'utf-8')

  assert.ok(layoutContent.includes('/creator/earnings'), 'CreatorLayout must have link to /creator/earnings')
  assert.ok(layoutContent.includes('Thu nhập tác giả'), 'CreatorLayout must display label')

  const routerPath = path.resolve('frontend/src/router/index.ts')
  const routerContent = fs.readFileSync(routerPath, 'utf-8')

  assert.ok(routerContent.includes("path: '/creator/earnings'"), 'Router must register /creator/earnings')
  assert.ok(routerContent.includes("name: 'creator-earnings'"), 'Router must have name creator-earnings')
  assert.ok(routerContent.includes("roles: ['creator', 'admin']"), 'Route must be protected with creator and admin roles')
})

test('7. CreatorEarningsPage displays data inconsistency alert when net revenue is negative', () => {
  const pagePath = path.resolve('frontend/src/pages/creator/CreatorEarningsPage.vue')
  const content = fs.readFileSync(pagePath, 'utf-8')

  assert.ok(content.includes('has_data_inconsistency'), 'Must check has_data_inconsistency flag')
  assert.ok(content.includes('Doanh thu thực nhận ròng trong kỳ này đang âm'), 'Must render warning alert for negative net revenue')
  assert.ok(content.includes('(summary?.net_creator_revenue ?? 0) < 0 ? \'text-danger\' : \'text-success\''), 'Must highlight negative net revenue in danger color')
})
