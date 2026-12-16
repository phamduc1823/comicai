<script setup lang="ts">
import { ref, onMounted } from 'vue'
import AdminLayout from '@/layouts/AdminLayout.vue'
import { AdminService } from '@/services/adminService'
import type { AdminBroadcastHistoryItem } from '@/types/admin'
import { getErrorMessage } from '@/services/httpClient'

// Form State
const title = ref('')
const message = ref('')
const broadcastType = ref<'announcement' | 'maintenance' | 'promotion' | 'update'>('announcement')
const targetAudience = ref<'all' | 'readers' | 'creators'>('all')
const actionUrl = ref('/')

const isSending = ref(false)
const toastMessage = ref<{ text: string; type: 'success' | 'error' } | null>(null)
const formErrors = ref<Record<string, string>>({})

// History State
const history = ref<AdminBroadcastHistoryItem[]>([])
const isLoadingHistory = ref(false)
const selected = ref<AdminBroadcastHistoryItem | null>(null)

const TYPE_LABELS: Record<string, string> = {
  announcement: 'Thông báo chung',
  maintenance: 'Bảo trì',
  promotion: 'Khuyến mãi / Sự kiện',
  update: 'Cập nhật tính năng',
}
const AUDIENCE_LABELS: Record<string, string> = {
  all: 'Toàn bộ người dùng',
  readers: 'Người đọc',
  creators: 'Người sáng tác',
}
const typeLabel = (type: string) => TYPE_LABELS[type] ?? type
const audienceLabel = (audience: string | null) => (audience ? AUDIENCE_LABELS[audience] ?? audience : 'Không ghi lại')

let toastTimer: ReturnType<typeof setTimeout> | null = null
function showToast(text: string, type: 'success' | 'error' = 'success') {
  if (toastTimer) clearTimeout(toastTimer)
  toastMessage.value = { text, type }
  toastTimer = setTimeout(() => {
    toastMessage.value = null
  }, 4000)
}

async function fetchHistory() {
  isLoadingHistory.value = true
  try {
    const res = await AdminService.getBroadcastsHistory({ per_page: 20 })
    history.value = res.data || []
  } catch (err: unknown) {
    console.error('Không thể tải lịch sử thông báo:', err)
  } finally {
    isLoadingHistory.value = false
  }
}

async function handleSendBroadcast() {
  formErrors.value = {}
  if (!title.value.trim()) {
    formErrors.value.title = 'Vui lòng nhập tiêu đề thông báo.'
    return
  }
  if (!message.value.trim()) {
    formErrors.value.message = 'Vui lòng nhập nội dung chi tiết.'
    return
  }

  isSending.value = true
  try {
    const res = await AdminService.broadcastNotification({
      title: title.value.trim(),
      message: message.value.trim(),
      broadcast_type: broadcastType.value,
      target_audience: targetAudience.value,
      action_url: actionUrl.value.trim() || undefined,
    })
    showToast(res.message || 'Đã phát thông báo hệ thống thành công!')
    title.value = ''
    message.value = ''
    actionUrl.value = '/'
    fetchHistory()
  } catch (err: unknown) {
    showToast(getErrorMessage(err, 'Không thể gửi thông báo.'), 'error')
  } finally {
    isSending.value = false
  }
}

function formatDate(dateStr: string | null) {
  if (!dateStr) return '—'
  return new Date(dateStr).toLocaleDateString('vi-VN', {
    hour: '2-digit',
    minute: '2-digit',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
  })
}

onMounted(() => {
  fetchHistory()
})
</script>

<template>
  <AdminLayout>
    <div class="admin-broadcast-page">
    <!-- Toast -->
    <div v-if="toastMessage" class="toast-wrapper" :class="toastMessage.type" role="status">
      <span class="toast-icon"><i :class="toastMessage.type === 'success' ? 'fa-solid fa-circle-check' : 'fa-solid fa-triangle-exclamation'" aria-hidden="true"></i></span>
      <span class="toast-text">{{ toastMessage.text }}</span>
    </div>

    <!-- Header -->
    <header class="page-header">
      <div>
        <h1 class="page-title">Thông Báo Hệ Thống</h1>
        <p class="page-subtitle">Gửi thông báo nội bộ trực tiếp đến chuông thông báo của người đọc và tác giả.</p>
      </div>
    </header>

    <div class="broadcast-layout">
      <!-- Form Panel -->
      <div class="broadcast-form-card">
        <h2 class="card-title">Tạo Thông Báo Mới</h2>
        <form @submit.prevent="handleSendBroadcast">
          <div class="form-group">
            <label class="form-label">Tiêu đề thông báo <span class="req">*</span></label>
            <input
              v-model="title"
              type="text"
              class="form-input"
              placeholder="Ví dụ: Lịch bảo trì hệ thống định kỳ..."
              required
            />
            <p v-if="formErrors.title" class="form-error">{{ formErrors.title }}</p>
          </div>

          <div class="form-group">
            <label class="form-label">Nội dung chi tiết <span class="req">*</span></label>
            <textarea
              v-model="message"
              class="form-textarea"
              rows="4"
              placeholder="Nhập thông điệp gửi đến người dùng..."
              required
            ></textarea>
            <p v-if="formErrors.message" class="form-error">{{ formErrors.message }}</p>
          </div>

          <div class="form-row">
            <div class="form-group flex-1">
              <label class="form-label">Loại thông báo</label>
              <select v-model="broadcastType" class="form-select">
                <option value="announcement">Thông báo chung</option>
                <option value="maintenance">Lịch bảo trì</option>
                <option value="promotion">Khuyến mãi / Sự kiện</option>
                <option value="update">Bản cập nhật tính năng</option>
              </select>
            </div>

            <div class="form-group flex-1">
              <label class="form-label">Đối tượng nhận</label>
              <select v-model="targetAudience" class="form-select">
                <option value="all">Toàn bộ người dùng hoạt động (Tất cả)</option>
                <option value="readers">Chỉ người đọc</option>
                <option value="creators">Chỉ người sáng tác</option>
              </select>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Đường dẫn điều hướng khi bấm</label>
            <input
              v-model="actionUrl"
              type="text"
              class="form-input"
              placeholder="/ hoặc /creator/comics hoặc /announcements..."
            />
          </div>

          <div class="form-actions">
            <button type="submit" class="btn btn-primary" :disabled="isSending">
              <span><template v-if="isSending">Đang phát sóng...</template><template v-else><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Phát thông báo ngay</template></span>
            </button>
          </div>
        </form>
      </div>

      <!-- Preview Panel -->
      <div class="preview-panel">
        <h2 class="card-title">Xem trước hiển thị</h2>
        <div class="notification-preview-card">
          <div class="preview-icon">
            <span v-if="broadcastType === 'maintenance'"><i class="fa-solid fa-wrench" aria-hidden="true"></i></span>
            <span v-else-if="broadcastType === 'promotion'"><i class="fa-solid fa-gift" aria-hidden="true"></i></span>
            <span v-else-if="broadcastType === 'update'"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i></span>
            <span v-else><i class="fa-solid fa-bullhorn" aria-hidden="true"></i></span>
          </div>
          <div class="preview-content">
            <h4 class="preview-title">{{ title || 'Tiêu đề thông báo mẫu' }}</h4>
            <p class="preview-body">{{ message || 'Nội dung thông báo sẽ xuất hiện tại đây khi người dùng mở chuông thông báo trên thanh Navbar...' }}</p>
            <div class="preview-footer">
              <span class="preview-badge">Thông báo từ quản trị viên</span>
              <span class="preview-time">Vừa xong</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- History Table -->
    <div class="history-section">
      <h2 class="section-title">Lịch Sử Các Lần Phát Sóng Gần Đây</h2>
      <div class="table-container">
        <div v-if="isLoadingHistory" class="loading-state">
          <span class="spinner"></span>
          <p>Đang tải lịch sử thông báo...</p>
        </div>

        <table v-else-if="history.length > 0" class="data-table">
          <thead>
            <tr>
              <th>Tiêu đề</th>
              <th>Gửi tới</th>
              <th>Thời gian phát</th>
              <th><span class="sr-only">Thao tác</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in history" :key="item.id" class="history-row" @click="selected = item">
              <td><strong>{{ item.title }}</strong></td>
              <td>{{ audienceLabel(item.target_audience) }} ({{ item.recipients_count }} người)</td>
              <td class="text-muted">{{ formatDate(item.created_at) }}</td>
              <td><button type="button" class="btn-detail" @click.stop="selected = item">Xem chi tiết</button></td>
            </tr>
          </tbody>
        </table>

        <div v-else class="empty-state">
          <span class="empty-icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></span>
          <h3>Chưa có thông báo hệ thống nào</h3>
          <p>Lịch sử các lần phát sóng sẽ được lưu vết tại đây.</p>
        </div>
      </div>
    </div>

    <div v-if="selected" class="detail-overlay" @click.self="selected = null" @keydown.esc="selected = null">
      <div class="detail-card" role="dialog" aria-modal="true" aria-label="Chi tiết thông báo">
        <h2 class="card-title">{{ selected.title }}</h2>
        <p class="detail-body">{{ selected.body }}</p>
        <dl class="detail-list">
          <dt>Loại</dt>
          <dd>{{ typeLabel(selected.broadcast_type) }}</dd>
          <dt>Gửi tới</dt>
          <dd>{{ audienceLabel(selected.target_audience) }}</dd>
          <dt>Số người nhận</dt>
          <dd>{{ selected.recipients_count }} (đã đọc {{ selected.read_count }})</dd>
          <dt>Người gửi</dt>
          <dd>{{ selected.sender_name || '—' }}</dd>
          <dt>Đường dẫn khi bấm</dt>
          <dd>{{ selected.action_url }}</dd>
          <dt>Thời gian phát</dt>
          <dd>{{ formatDate(selected.created_at) }}</dd>
        </dl>
        <div class="form-actions">
          <button type="button" class="btn btn-primary" autofocus @click="selected = null">Đóng</button>
        </div>
      </div>
    </div>
    </div>
  </AdminLayout>
</template>

<style scoped>
.admin-broadcast-page {
  padding: 0;
  color: var(--text-main, #e2e8f0);
}

.page-header {
  margin-bottom: 24px;
}

.page-title {
  font-size: 24px;
  font-weight: 700;
  color: #fff;
}

.page-subtitle {
  color: #94a3b8;
  font-size: 14px;
  margin-top: 4px;
}

.broadcast-layout {
  display: grid;
  grid-template-columns: 1.5fr 1fr;
  gap: 24px;
  margin-bottom: 32px;
}

@media (max-width: 900px) {
  .broadcast-layout {
    grid-template-columns: 1fr;
  }
}

.broadcast-form-card,
.preview-panel {
  background: #1e293b;
  border: 1px solid #334155;
  border-radius: 12px;
  padding: 24px;
}

.card-title {
  font-size: 16px;
  font-weight: 700;
  color: #fff;
  margin-bottom: 18px;
}

.form-group {
  margin-bottom: 16px;
}

.form-row {
  display: flex;
  gap: 16px;
}

.flex-1 {
  flex: 1;
}

.form-label {
  display: block;
  font-size: 13px;
  font-weight: 600;
  color: #94a3b8;
  margin-bottom: 6px;
}

.form-input,
.form-textarea,
.form-select {
  width: 100%;
  background: #0f172a;
  border: 1px solid #334155;
  color: #fff;
  padding: 10px 14px;
  border-radius: 8px;
  font-size: 14px;
}

.form-actions {
  margin-top: 24px;
  display: flex;
  justify-content: flex-end;
}

.btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 10px 20px;
  font-size: 14px;
  font-weight: 600;
  border-radius: 8px;
  border: none;
  cursor: pointer;
  transition: all 0.2s;
}

.btn-primary {
  background: #0284c7;
  color: #fff;
}
.btn-primary:hover {
  background: #0369a1;
}

.notification-preview-card {
  display: flex;
  gap: 14px;
  background: #0f172a;
  border: 1px solid #334155;
  border-radius: 10px;
  padding: 16px;
  box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.3);
}

.preview-icon {
  font-size: 24px;
  line-height: 1;
}

.preview-title {
  font-size: 14px;
  font-weight: 700;
  color: #fff;
  margin-bottom: 4px;
}

.preview-body {
  font-size: 13px;
  color: #cbd5e1;
  line-height: 1.5;
  margin-bottom: 10px;
}

.preview-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.preview-badge {
  background: rgba(56, 189, 248, 0.15);
  color: #38bdf8;
  font-size: 11px;
  padding: 2px 6px;
  border-radius: 4px;
  font-weight: 600;
}

.preview-time {
  font-size: 11px;
  color: #64748b;
}

.history-section {
  margin-top: 24px;
}

.section-title {
  font-size: 18px;
  font-weight: 700;
  color: #fff;
  margin-bottom: 16px;
}

.table-container {
  background: #1e293b;
  border-radius: 12px;
  border: 1px solid #334155;
  overflow: hidden;
}

.data-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
  font-size: 14px;
}

.data-table th,
.data-table td {
  padding: 14px 18px;
  border-bottom: 1px solid #334155;
}

.data-table th {
  background: #0f172a;
  color: #94a3b8;
  font-weight: 600;
  text-transform: uppercase;
  font-size: 12px;
  letter-spacing: 0.05em;
}

.desc-text {
  max-width: 450px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.type-pill {
  background: #334155;
  color: #38bdf8;
  padding: 3px 8px;
  border-radius: 4px;
  font-size: 12px;
}

.history-row {
  cursor: pointer;
}

.history-row:hover {
  background: #273449;
}

.btn-detail {
  background: none;
  border: 1px solid #334155;
  color: #38bdf8;
  border-radius: 6px;
  padding: 4px 10px;
  cursor: pointer;
  white-space: nowrap;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
}

.detail-overlay {
  position: fixed;
  inset: 0;
  background: rgba(2, 6, 23, 0.75);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  z-index: 1000;
}

.detail-card {
  background: #1e293b;
  border: 1px solid #334155;
  border-radius: 12px;
  padding: 24px;
  width: min(520px, 100%);
  max-height: 85vh;
  overflow-y: auto;
}

.detail-body {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  background: #0f172a;
  border-radius: 8px;
  padding: 12px;
  margin-bottom: 16px;
}

.detail-list {
  display: grid;
  grid-template-columns: auto 1fr;
  gap: 8px 16px;
  font-size: 14px;
}

.detail-list dt {
  color: #94a3b8;
}

.detail-list dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.toast-wrapper {
  position: fixed;
  top: 24px;
  right: 24px;
  background: #0f172a;
  border: 1px solid #334155;
  padding: 14px 20px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  gap: 10px;
  z-index: 1100;
}

.toast-wrapper.success {
  border-color: #10b981;
}

.toast-wrapper.error {
  border-color: #ef4444;
}

.loading-state,
.empty-state {
  padding: 48px 24px;
  text-align: center;
  color: #94a3b8;
}
</style>
