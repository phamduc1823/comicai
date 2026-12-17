<script setup lang="ts">
import type { PolicySection } from '@/types/policy'

defineProps<{ sections: PolicySection[] }>()
</script>

<template>
  <article class="terms-content">
    <section v-for="(section, index) in sections" :id="section.id" :key="section.id">
      <h2>{{ index + 1 }}. {{ section.title }}</h2>
      <p v-for="text in section.paragraphs" :key="text">{{ text }}</p>
      <ul v-if="section.items">
        <li v-for="item in section.items" :key="item">{{ item }}</li>
      </ul>
      <p v-if="section.note" class="terms-note">{{ section.note }}</p>
    </section>
  </article>
</template>

<style scoped>
.terms-content section {
  scroll-margin-top: 96px;
  margin-bottom: 36px;
}

.terms-content h2 {
  font-size: 20px;
  line-height: 1.4;
  color: #ffffff;
  margin: 0 0 12px;
}

.terms-content p,
.terms-content li {
  font-size: 16px;
  line-height: 1.7;
  color: var(--color-text-secondary);
}

.terms-content p {
  margin: 0 0 12px;
}

.terms-content ul {
  list-style: disc;
  margin: 0 0 12px;
  padding-left: 22px;
}

.terms-content li {
  margin-bottom: 6px;
}

.terms-content .terms-note {
  padding: 12px 16px;
  border-radius: 8px;
  background: rgba(56, 189, 248, 0.08);
  color: #e2e8f0;
}
</style>
