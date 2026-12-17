<script setup lang="ts">
import PolicyDocument from '@/components/legal/PolicyDocument.vue'
import { CREATOR_POLICY_SECTIONS, CREATOR_POLICY_TITLE, CREATOR_POLICY_VERSION } from '@/content/creatorPolicy'
</script>

<template>
  <PolicyDocument
    :title="CREATOR_POLICY_TITLE"
    :version="CREATOR_POLICY_VERSION"
    :sections="CREATOR_POLICY_SECTIONS"
  />
</template>
