/**
 * Tên tiếng Việt cho các mã lưu trong database. Database và API giữ nguyên mã tiếng Anh,
 * chỉ phần hiển thị đi qua đây. Mã lạ hiện "Khác" thay vì lộ tiếng Anh ra ngoài.
 */
type Labels = Record<string, string>

const pick = (labels: Labels, code: string | null | undefined, fallback = 'Khác'): string =>
  code ? (labels[code] ?? fallback) : '—'

const ROLES: Labels = { reader: 'Người đọc', creator: 'Người sáng tác', admin: 'Quản trị viên' }

const COIN_TRANSACTIONS: Labels = {
  welcome_bonus: 'Thưởng chào mừng',
  comic_purchase: 'Mua truyện VIP',
  chapter_unlock: 'Mở khóa chương VIP',
  refund: 'Hoàn Coin',
  faucet: 'Coin thử nghiệm',
  top_up: 'Nạp Coin',
  bank_transfer_topup: 'Nạp Coin chuyển khoản',
  creator_revenue: 'Doanh thu sáng tác',
  creator_clawback: 'Thu hồi doanh thu',
  creator_withdrawal: 'Rút tiền',
  admin_withdrawal: 'Rút tiền nền tảng',
  platform_reversal: 'Hoàn doanh thu nền tảng',
  debt_incurred: 'Nợ phát sinh',
  debt_recovered: 'Thu hồi nợ',
  withdrawal_hold: 'Tạm giữ để rút tiền',
  withdrawal_refund: 'Hoàn tiền rút',
  ai_usage_debit: 'Phí dùng AI',
  ai_usage_refund: 'Hoàn Coin AI',
}

const WITHDRAWABLE_LEDGER: Labels = {
  backfill_initial: 'Ghi nhận số dư ban đầu',
  earning_credit: 'Cộng doanh thu',
  spending_debit: 'Trừ do chi tiêu',
  clawback_debit: 'Thu hồi do hoàn tiền',
  refund_restore: 'Khôi phục do hoàn tiền',
  withdrawal_hold: 'Tạm giữ để rút tiền',
  withdrawal_refund: 'Hoàn tiền rút',
  manual_reconciliation: 'Đối soát thủ công',
}

const AUDIT_ACTIONS: Labels = {
  created: 'Tạo đơn',
  cancelled_by_user: 'Người dùng hủy đơn',
  user_transferred: 'Người dùng báo đã chuyển khoản',
  confirmed: 'Xác nhận đã nhận tiền',
  rejected: 'Từ chối',
  expired: 'Hết hạn',
  reveal_bank_account: 'Xem số tài khoản ngân hàng',
}

const CONTENT_STATUS: Labels = {
  draft: 'Bản nháp',
  pending: 'Chờ duyệt',
  approved: 'Đã duyệt',
  published: 'Đã phát hành',
  rejected: 'Bị từ chối',
  ongoing: 'Đang tiến hành',
  completed: 'Đã hoàn thành',
  hiatus: 'Tạm ngưng',
  active: 'Hoạt động',
  revoked: 'Đã thu hồi',
  canceled: 'Đã hủy',
  cancelled: 'Đã hủy',
}

export const roleLabel = (role: string | null | undefined): string => pick(ROLES, role)
export const transactionLabel = (type: string | null | undefined): string => pick(COIN_TRANSACTIONS, type)
export const withdrawableLedgerLabel = (type: string | null | undefined): string => pick(WITHDRAWABLE_LEDGER, type)
export const auditActionLabel = (action: string | null | undefined): string => pick(AUDIT_ACTIONS, action)
export const statusLabel = (status: string | null | undefined): string => pick(CONTENT_STATUS, status)
export const ageRatingLabel = (rating: string | null | undefined): string =>
  !rating || rating === 'all' ? 'Mọi lứa tuổi' : rating.toUpperCase()

const AI_FEATURES: Labels = {
  chatbot: 'Chat với AI',
  search: 'Tìm kiếm bằng AI',
  post_assistant: 'AI hỗ trợ viết bài',
}

/** Mô tả giao dịch cũ có kèm mã tính năng AI, ví dụ "(chatbot)". */
export const transactionDescription = (description: string | null | undefined): string =>
  (description ?? '')
    .replace(/\((chatbot|search|post_assistant)\)/g, (_, code: string) => `(${AI_FEATURES[code]})`)
    .replace(/\bAI_[A-Z_]+\b/g, 'dịch vụ AI gặp sự cố')

/**
 * Số Coin thay đổi có dấu, lấy từ số dư trước và sau. Cột amount lưu số dương cho cả khoản trừ,
 * nên không suy được dấu từ nó.
 */
export const coinChange = (tx: { amount: number; balance_before?: number; balance_after?: number }): string => {
  const delta =
    typeof tx.balance_before === 'number' && typeof tx.balance_after === 'number'
      ? tx.balance_after - tx.balance_before
      : tx.amount
  return delta > 0 ? `+${delta}` : delta < 0 ? `−${Math.abs(delta)}` : '0'
}
