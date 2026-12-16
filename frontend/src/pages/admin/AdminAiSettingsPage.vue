<script setup lang="ts">
import { onMounted, ref } from 'vue'
import AdminLayout from '@/layouts/AdminLayout.vue'
import { AdminService } from '@/services/adminService'
import { getErrorMessage } from '@/services/httpClient'
import type { AdminAiFeature, AdminAiSettings } from '@/types/admin'

type Unit = 'daily' | 'hour' | 'day' | 'month'
type Row = AdminAiFeature & { unit: Unit; amount: number }

const UNIT_HOURS = { hour: 1, day: 24, month: 720 } as const

const rows = ref<Row[]>([])
const aiEnabled = ref(true)
const providerReady = ref(true)
const isLoading = ref(true)
const isSaving = ref(false)
const notice = ref<{ text: string; type: 'success' | 'error' } | null>(null)

function toRow(feature: AdminAiFeature): Row {
  const hours = feature.free_reset_hours
  if (hours === 0) return { ...feature, unit: 'daily', amount: 1 }
  // Show the largest unit that divides the value exactly.
  const unit = (['month', 'day', 'hour'] as const).find((u) => hours % UNIT_HOURS[u] === 0) ?? 'hour'
  return { ...feature, unit, amount: hours / UNIT_HOURS[unit] }
}

function apply(settings: AdminAiSettings) {
  aiEnabled.value = settings.ai_enabled
  providerReady.value = settings.provider_ready
  rows.value = settings.features.map(toRow)
}

async function load() {
  isLoading.value = true
  try {
    apply((await AdminService.getAiSettings()).data)
  } catch (error: unknown) {
    notice.value = { text: getErrorMessage(error, 'Không thể tải cài đặt AI.'), type: 'error' }
  } finally {
    isLoading.value = false
  }
}

async function save() {
  notice.value = null
  isSaving.value = true
  try {
    const features = Object.fromEntries(
      rows.value.map((row) => [
        row.key,
        {
          enabled: row.enabled,
          price: row.price,
          free_limit: row.free_limit,
          free_reset_hours: row.unit === 'daily' ? 0 : row.amount * UNIT_HOURS[row.unit],
        },
      ])
    )
    const response = await AdminService.updateAiSettings(features)
    apply(response.data)
    notice.value = { text: response.message || 'Đã lưu cài đặt AI.', type: 'success' }
  } catch (error: unknown) {
    notice.value = { text: getErrorMessage(error, 'Không thể lưu cài đặt AI.'), type: 'error' }
  } finally {
    isSaving.value = false
  }
}

onMounted(load)
</script>

<template>
  <AdminLayout>
    <div class="ai-settings">
      <header class="head">
        <h1>Quản lý AI</h1>
        <p>Bật/tắt từng chức năng, giá Coin mỗi lượt và lượt dùng miễn phí. Lưu xong có hiệu lực ngay.</p>
      </header>

      <p v-if="!aiEnabled" class="warn" role="alert">
        AI đang tắt toàn hệ thống (AI_ENABLED trong .env). Các nút bên dưới chưa có tác dụng cho đến khi bật lại.
      </p>
      <p v-else-if="!providerReady" class="warn" role="alert">
        Chưa có khóa Gemini hợp lệ trên máy chủ nên AI chưa trả lời được.
      </p>

      <p v-if="isLoading">Đang tải cài đặt...</p>
      <form v-else-if="rows.length" @submit.prevent="save">
        <section v-for="row in rows" :key="row.key" class="card">
          <div class="card-head">
            <h2>{{ row.label }}</h2>
            <label class="switch">
              <input v-model="row.enabled" type="checkbox" role="switch" :data-test="`enabled-${row.key}`" />
              <span>{{ row.enabled ? 'Đang bật' : 'Đang tắt' }}</span>
            </label>
          </div>

          <div class="fields">
            <label>
              <span>Giá mỗi lượt (Coin)</span>
              <input v-model.number="row.price" type="number" min="1" max="10000" step="1" required />
            </label>
            <label>
              <span>Số lượt miễn phí</span>
              <input v-model.number="row.free_limit" type="number" min="0" max="100" step="1" required />
            </label>
            <label>
              <span>Lượt miễn phí được cấp lại</span>
              <select v-model="row.unit">
                <option value="daily">Mỗi ngày lúc 0h</option>
                <option value="hour">Sau số giờ</option>
                <option value="day">Sau số ngày</option>
                <option value="month">Sau số tháng (30 ngày)</option>
              </select>
            </label>
            <label v-if="row.unit !== 'daily'">
              <span>Số {{ row.unit === 'hour' ? 'giờ' : row.unit === 'day' ? 'ngày' : 'tháng' }}</span>
              <input v-model.number="row.amount" type="number" min="1" step="1" required />
            </label>
          </div>
        </section>

        <div class="actions">
          <p v-if="notice" :class="['notice', notice.type]" role="status">{{ notice.text }}</p>
          <button type="submit" class="btn-save" :disabled="isSaving">{{ isSaving ? 'Đang lưu...' : 'Lưu cài đặt' }}</button>
        </div>
      </form>
      <p v-if="!isLoading && !rows.length && notice" :class="['notice', notice.type]">{{ notice.text }}</p>
    </div>
  </AdminLayout>
</template>

<style scoped>
.ai-settings {
  color: #e2e8f0;
  max-width: 960px;
}

.head {
  margin-bottom: 20px;
}

.head h1 {
  font-size: 24px;
  font-weight: 700;
  color: #fff;
}

.head p {
  color: #94a3b8;
  font-size: 14px;
  margin-top: 4px;
}

.card {
  background: #1e293b;
  border: 1px solid #334155;
  border-radius: 12px;
  padding: 20px;
  margin-bottom: 16px;
}

.card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.card-head h2 {
  font-size: 16px;
  font-weight: 700;
  color: #fff;
}

.switch {
  display: flex;
  align-items: center;
  gap: 8px;
  cursor: pointer;
  font-weight: 600;
  white-space: nowrap;
}

.switch input {
  width: 18px;
  height: 18px;
}

.fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 14px;
}

.fields label {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;
  color: #94a3b8;
}

.fields input,
.fields select {
  background: #0f172a;
  border: 1px solid #334155;
  color: #fff;
  padding: 10px 12px;
  border-radius: 8px;
  font-size: 14px;
}

.actions {
  display: flex;
  justify-content: flex-end;
  align-items: center;
  gap: 16px;
}

.btn-save {
  background: #0284c7;
  color: #fff;
  border: none;
  border-radius: 8px;
  padding: 10px 24px;
  font-weight: 600;
  cursor: pointer;
}

.btn-save:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.warn {
  border: 1px solid #ca8a04;
  color: #facc15;
  border-radius: 8px;
  padding: 10px 14px;
  margin-bottom: 16px;
}

.notice.success {
  color: #34d399;
}

.notice.error {
  color: #f87171;
}
</style>
