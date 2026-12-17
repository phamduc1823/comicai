<script setup lang="ts">
import PolicyContent from '@/components/legal/PolicyContent.vue'
import type { PolicySection } from '@/types/policy'

defineProps<{ title: string; version: string; sections: PolicySection[] }>()

// Không dùng liên kết neo để tránh router can thiệp vị trí cuộn.
function goTo(id: string) {
  document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
</script>

<template>
  <div class="terms-page">
    <header class="terms-header">
      <h1>{{ title }}</h1>
      <p>Phiên bản {{ version.split('-').reverse().join('/') }}</p>
    </header>

    <div class="terms-body">
      <nav class="terms-toc" aria-label="Mục lục điều khoản">
        <ol>
          <li v-for="section in sections" :key="section.id">
            <button type="button" @click="goTo(section.id)">{{ section.title }}</button>
          </li>
        </ol>
      </nav>

      <PolicyContent :sections="sections" />
    </div>
  </div>
</template>

<style scoped>
.terms-page {
  max-width: 1120px;
  margin: 0 auto;
  padding: 40px var(--spacing-md) 64px;
}

.terms-header h1 {
  font-size: clamp(24px, 4vw, 34px);
  line-height: 1.3;
  color: #ffffff;
  margin: 0 0 8px;
}

.terms-header p {
  color: var(--color-text-muted);
  margin: 0 0 32px;
}

.terms-body {
  display: grid;
  grid-template-columns: 280px minmax(0, 1fr);
  gap: 48px;
  align-items: start;
}

.terms-toc {
  position: sticky;
  top: 96px;
}

.terms-toc ol {
  list-style: decimal;
  margin: 0;
  padding-left: 24px;
  color: var(--color-text-muted);
}

.terms-toc button {
  background: none;
  border: 0;
  padding: 6px 0;
  font: inherit;
  font-size: 14px;
  text-align: left;
  color: var(--color-text-secondary);
  cursor: pointer;
}

.terms-toc button:hover,
.terms-toc button:focus-visible {
  color: var(--color-primary);
}

@media (max-width: 860px) {
  .terms-body {
    grid-template-columns: 1fr;
    gap: 32px;
  }

  .terms-toc {
    position: static;
  }
}
</style>
