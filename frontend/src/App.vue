<script setup lang="ts">
import FloatingChatbot from '@/components/chatbot/FloatingChatbot.vue'
import DefaultLayout from '@/layouts/DefaultLayout.vue'
</script>

<template>
  <DefaultLayout>
    <RouterView />
  </DefaultLayout>
  <FloatingChatbot />
</template>
