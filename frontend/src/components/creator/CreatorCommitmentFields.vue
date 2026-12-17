<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { CreatorApplicationService } from '@/services/creatorApplicationService'
import { getErrorMessage } from '@/services/httpClient'
import type { CreatorCommitmentForm } from '@/types/creatorApplication'

const commitment = defineModel<CreatorCommitmentForm>({ required: true })
defineProps<{ errors: Record<string, string>; disabled: boolean }>()
const emit = defineEmits<{ edited: [field: string] }>()

// Báo cho biểu mẫu xóa lỗi cũ của trường vừa được sửa.
for (const field of ['phone', 'phone_verified', 'accept_commitment', 'accept_revenue', 'consent_phone'] as const) {
  watch(
    () => commitment.value[field],
    () => emit('edited', field === 'phone_verified' ? 'phone' : field)
  )
}

const code = ref('')
const codeSentTo = ref<string | null>(null)
const demoCode = ref<string | null>(null)
const isBusy = ref(false)
const phoneError = ref<string | null>(null)
const isCodeStep = computed(() => !!codeSentTo.value && codeSentTo.value === commitment.value.phone)

watch(
  () => commitment.value.phone,
  () => {
    commitment.value.phone_verified = false
    phoneError.value = null
    code.value = ''
    // Đổi số thì mã cũ không còn dùng được, phải lấy mã mới.
    codeSentTo.value = null
    demoCode.value = null
  }
)

async function run(action: () => Promise<void>, fallback: string) {
  if (isBusy.value) return
  isBusy.value = true
  phoneError.value = null
  try {
    await action()
  } catch (err: unknown) {
    phoneError.value = getErrorMessage(err, fallback)
  } finally {
    isBusy.value = false
  }
}

function sendCode() {
  const phone = commitment.value.phone
  return run(async () => {
    const res = await CreatorApplicationService.sendPhoneCode(phone)
    codeSentTo.value = phone
    demoCode.value = res.demo_code
    code.value = ''
  }, 'Không gửi được mã xác minh.')
}

function verifyCode() {
  const phone = commitment.value.phone
  return run(async () => {
    await CreatorApplicationService.verifyPhoneCode(phone, code.value.trim())
    commitment.value.phone_verified = true
  }, 'Không kiểm tra được mã xác minh.')
}
</script>

<template>
  <div class="field">
    <label for="creator-phone">Số điện thoại <span class="required">*</span></label>
    <div class="inline">
      <input
        id="creator-phone"
        v-model.trim="commitment.phone"
        type="tel"
        maxlength="20"
        placeholder="0912345678"
        autocomplete="tel"
        :disabled="disabled || isBusy"
      />
      <span v-if="commitment.phone_verified" class="verified" role="status">
        <i class="fa-solid fa-check" aria-hidden="true"></i> Đã xác minh
      </span>
      <button v-else type="button" :disabled="disabled || isBusy || !commitment.phone" @click="sendCode">
        {{ isCodeStep ? 'Gửi lại mã' : 'Lấy mã xác minh' }}
      </button>
    </div>

    <div v-if="isCodeStep && !commitment.phone_verified" class="code-step">
      <p v-if="demoCode" class="demo" role="status">
        Chế độ thử nghiệm, chưa gửi SMS thật. Mã của bạn: <strong>{{ demoCode }}</strong>
      </p>
      <label for="creator-phone-code">Mã xác minh 6 chữ số</label>
      <div class="inline">
        <input
          id="creator-phone-code"
          v-model="code"
          type="text"
          inputmode="numeric"
          maxlength="6"
          autocomplete="one-time-code"
          :disabled="disabled || isBusy"
          @keydown.enter.prevent="verifyCode"
        />
        <button type="button" :disabled="disabled || isBusy || code.trim().length !== 6" @click="verifyCode">
          Xác minh
        </button>
      </div>
    </div>
    <p v-if="phoneError || errors.phone" class="error" role="alert">{{ phoneError || errors.phone }}</p>
  </div>

  <fieldset class="commitments" :disabled="disabled">
    <legend>Cam kết</legend>
    <label class="check">
      <input v-model="commitment.accept_commitment" type="checkbox" />
      <span>
        Tôi đã đọc và đồng ý với
        <a href="/creator-policy" target="_blank" rel="noopener">Quy định người đăng truyện</a>
        và <a href="/terms" target="_blank" rel="noopener">Điều khoản bản quyền</a>. <strong>Tôi chỉ đăng truyện do mình sáng tác
        hoặc đã được chủ sở hữu cho phép, và tự chịu mọi trách nhiệm pháp lý về bản quyền</strong> nếu có khiếu nại hay
        vi phạm.
      </span>
    </label>
    <p v-if="errors.accept_commitment" class="error" role="alert">{{ errors.accept_commitment }}</p>

    <label class="check">
      <input v-model="commitment.accept_revenue" type="checkbox" />
      <span>
        Tôi đồng ý với chính sách chia doanh thu và rút tiền: <strong>tôi nhận 70% giá bán mỗi lượt mua truyện VIP,
        BlueToon giữ 30%; mỗi lần rút từ 50.000 đồng</strong> và chỉ rút được Coin từ doanh thu.
      </span>
    </label>
    <p v-if="errors.accept_revenue" class="error" role="alert">{{ errors.accept_revenue }}</p>

    <label class="check">
      <input v-model="commitment.consent_phone" type="checkbox" />
      <span>Tôi đồng ý cho BlueToon lưu số điện thoại của tôi để liên hệ khi có khiếu nại.</span>
    </label>
    <p v-if="errors.consent_phone" class="error" role="alert">{{ errors.consent_phone }}</p>
  </fieldset>
</template>

<style scoped>
.field {
  margin-bottom: 24px;
}

.field label {
  display: block;
  margin-bottom: 8px;
  font-size: 14px;
  font-weight: 600;
  color: #f0f6fc;
}

.required,
.error {
  color: #f85149;
}

.error {
  margin: 6px 0 0;
  font-size: 13px;
  line-height: 1.5;
}

.field input {
  width: 100%;
  box-sizing: border-box;
  padding: 10px 14px;
  background: #0d1117;
  border: 1px solid #30363d;
  border-radius: 6px;
  color: #e6edf3;
  font-size: 14px;
}

.field input:focus {
  outline: none;
  border-color: #58a6ff;
  box-shadow: 0 0 0 3px rgba(88, 166, 255, 0.2);
}

.inline {
  display: flex;
  align-items: center;
  gap: 10px;
}

.inline input {
  flex: 1;
  min-width: 0;
}

.inline button {
  flex-shrink: 0;
  padding: 10px 14px;
  border: 1px solid #58a6ff;
  border-radius: 6px;
  background: transparent;
  color: #58a6ff;
  font: inherit;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
}

.inline button:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.verified {
  flex-shrink: 0;
  color: #3fb950;
  font-size: 14px;
  font-weight: 600;
}

.code-step {
  margin-top: 14px;
}

.demo {
  margin: 0 0 12px;
  padding: 10px 14px;
  border-radius: 6px;
  background: rgba(227, 179, 65, 0.12);
  color: #e3b341;
  font-size: 14px;
}

.commitments {
  margin: 0 0 24px;
  padding: 18px 20px;
  border: 1px solid rgba(227, 179, 65, 0.4);
  border-radius: 8px;
}

.commitments legend {
  padding: 0 8px;
  font-weight: 600;
  color: #e3b341;
}

.commitments a {
  color: #58a6ff;
  text-decoration: underline;
}

.check {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  font-size: 14px;
  line-height: 1.6;
  color: #e6edf3;
  cursor: pointer;
}

.check:not(:first-of-type) {
  margin-top: 14px;
}

.check input {
  flex-shrink: 0;
  width: 18px;
  height: 18px;
  margin-top: 2px;
}

@media (max-width: 460px) {
  .inline {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
