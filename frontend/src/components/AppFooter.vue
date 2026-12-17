<script setup lang="ts">
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const authStore = useAuthStore()
</script>

<template>
  <footer class="app-footer">
    <div class="footer-container">
      <!-- Khu vực trên: Thông tin liên hệ -->
      <div class="footer-contact-section">
        <div class="office-column">
          <h3 class="office-title">Văn phòng Việt Nam</h3>
          <ul class="contact-list">
            <li class="contact-item">
              <span class="contact-icon" aria-hidden="true">
                <i class="fa-solid fa-phone" aria-hidden="true"></i>
              </span>
              <span class="contact-label">Điện thoại:</span>
              <a href="tel:+84868985928" class="contact-link">+(84) 868985928</a>
            </li>

            <li class="contact-item">
              <span class="contact-icon" aria-hidden="true">
                <i class="fa-solid fa-envelope" aria-hidden="true"></i>
              </span>
              <span class="contact-label">Email:</span>
              <a href="mailto:bluetoon@gmail.com" class="contact-link">bluetoon@gmail.com</a>
            </li>

            <li class="contact-item">
              <span class="contact-icon" aria-hidden="true">
                <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
              </span>
              <span class="contact-label">Địa chỉ:</span>
              <span class="contact-text">18 Pham Hung</span>
            </li>
          </ul>
        </div>

        <nav class="office-column" aria-labelledby="footer-terms-title">
          <h3 id="footer-terms-title" class="office-title">Điều khoản dịch vụ</h3>
          <ul class="contact-list">
            <li class="contact-item">
              <RouterLink to="/terms" class="contact-link">Điều khoản dịch vụ của BlueToon</RouterLink>
            </li>
            <li v-if="authStore.userRole === 'creator'" class="contact-item">
              <RouterLink to="/creator-policy" class="contact-link">Quy định người đăng truyện</RouterLink>
            </li>
          </ul>
        </nav>
      </div>

      <!-- Đường phân cách ngang -->
      <div class="footer-divider" role="separator"></div>

      <!-- Khu vực dưới: Copyright -->
      <div class="footer-bottom-section">
        <p class="copyright-text">
          Bản quyền © 2026 BlueToon
        </p>
      </div>
    </div>
  </footer>
</template>

<style scoped>
.app-footer {
  background: linear-gradient(180deg, rgba(17, 24, 39, 0.98) 0%, rgba(11, 15, 25, 1) 100%);
  border-top: 1px solid rgba(56, 189, 248, 0.15);
  padding: 44px 0 28px;
  margin-top: auto;
  font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, sans-serif;
  color: var(--color-text-primary);
}

.footer-container {
  max-width: 1440px;
  margin: 0 auto;
  padding: 0 var(--spacing-xl);
  display: flex;
  flex-direction: column;
}

/* Khu vực trên: Thông tin liên hệ */
.footer-contact-section {
  display: flex;
  flex-wrap: wrap;
  gap: 32px 96px;
}

.office-column {
  max-width: 480px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.office-title {
  font-size: 20px;
  font-weight: 700;
  color: #ffffff;
  letter-spacing: -0.01em;
  margin: 0;
  display: flex;
  align-items: center;
  gap: 8px;
}

.office-title::before {
  content: '';
  display: inline-block;
  width: 4px;
  height: 18px;
  background: linear-gradient(180deg, var(--color-primary), #0284c7);
  border-radius: var(--radius-xs);
}

.contact-list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.contact-item {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 15px;
  line-height: 1.5;
  color: var(--color-text-secondary);
}

.contact-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  color: var(--color-primary);
  flex-shrink: 0;
}

.contact-label {
  font-weight: 600;
  color: #cbd5e1;
  min-width: 62px;
}

.contact-link {
  color: #f1f5f9;
  text-decoration: none;
  transition: color var(--transition-fast);
  word-break: break-word;
}

.contact-link:hover {
  color: var(--color-primary);
  text-decoration: underline;
}

.contact-text {
  color: #f1f5f9;
  word-break: break-word;
}

/* Đường phân cách ngang */
.footer-divider {
  height: 1px;
  background: linear-gradient(
    90deg,
    rgba(56, 189, 248, 0.3) 0%,
    rgba(255, 255, 255, 0.12) 40%,
    rgba(255, 255, 255, 0.05) 100%
  );
  margin: 32px 0 20px;
  width: 100%;
}

/* Khu vực dưới: Copyright */
.footer-bottom-section {
  display: flex;
  align-items: center;
  justify-content: center;
  text-align: center;
}

.copyright-text {
  font-size: 14px;
  color: var(--color-text-muted);
  margin: 0;
  letter-spacing: 0.01em;
  text-align: center;
}

/* Responsive */
@media (max-width: 1100px) {
  .footer-container {
    padding: 0 var(--spacing-md);
  }
}

@media (max-width: 640px) {
  .app-footer {
    padding: 32px 0 20px;
  }

  .footer-container {
    padding: 0 var(--spacing-sm);
  }

  .office-column {
    max-width: 100%;
    gap: 14px;
  }

  .office-title {
    font-size: 18px;
  }

  .contact-item {
    font-size: 14px;
    gap: 8px;
    flex-wrap: wrap;
  }

  .contact-label {
    min-width: 56px;
  }

  .footer-divider {
    margin: 24px 0 16px;
  }

  .copyright-text {
    font-size: 13px;
  }
}
</style>
