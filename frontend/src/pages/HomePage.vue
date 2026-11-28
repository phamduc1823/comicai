<script setup lang="ts">
import { ref } from 'vue'
import BannerSlider from '@/components/BannerSlider.vue'
import HomeSearchSection from '@/components/HomeSearchSection.vue'
import HomeDiscoverySections from '@/components/HomeDiscoverySections.vue'

// Dual-State Track: false = State A (Discovery 5 sections), true = State B (Search / Filter active)
const isSearchActive = ref(false)

function handleSearchStateChange(active: boolean) {
  isSearchActive.value = active
}
</script>

<template>
  <div class="home-page">
    <!-- Hero Banner Slider -->
    <BannerSlider />

    <!-- Main Comic Catalog Search & Filter Section (Always holds search form & filters; results shown in State B) -->
    <HomeSearchSection @search-state-change="handleSearchStateChange" />

    <!-- State A: 5 Discovery Sections in EXACT order (Visible only when not searching/filtering) -->
    <HomeDiscoverySections v-show="!isSearchActive" />
  </div>
</template>

<style scoped>
.home-page {
  padding-bottom: var(--spacing-3xl);
  display: flex;
  flex-direction: column;
}
</style>
