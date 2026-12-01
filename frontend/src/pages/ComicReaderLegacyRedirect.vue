<script setup lang="ts">
import { onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { CatalogService } from '@/services/catalogService'
import { formatChapterNumber } from '@/utils/chapter'

const route = useRoute()
const router = useRouter()

onMounted(async () => {
  const comicParam = String(route.params.slug || '').trim()
  const chapterParam = String(route.params.chapterId || '').trim()

  if (!comicParam) {
    router.replace('/comics')
    return
  }

  try {
    // Fetch chapter list and comic detail if numeric ID
    const [chaptersRes, comicRes] = await Promise.allSettled([
      CatalogService.getChapters(comicParam),
      /^\d+$/.test(comicParam) ? CatalogService.getComicDetail(comicParam) : Promise.resolve(null),
    ])

    const chapters = chaptersRes.status === 'fulfilled' ? (chaptersRes.value?.data || []) : []
    const comicDetail = (comicRes.status === 'fulfilled' && comicRes.value && 'data' in comicRes.value)
      ? comicRes.value.data
      : null
    const comicSlug = comicDetail?.slug || comicParam

    // Match chapter by ID first, then by chapter_number
    const targetChapter =
      chapters.find((c) => String(c.id) === chapterParam) ||
      chapters.find(
        (c) =>
          String(c.chapter_number) === chapterParam ||
          formatChapterNumber(c.chapter_number) === formatChapterNumber(chapterParam)
      )

    if (targetChapter) {
      const chapterNum = formatChapterNumber(targetChapter.chapter_number)
      router.replace({
        path: `/comics/${encodeURIComponent(comicSlug)}/chapters/${encodeURIComponent(chapterNum)}`,
        query: route.query,
        hash: route.hash,
      })
      return
    }

    // Fallback: If chapter not matched, redirect to comic detail page
    router.replace(`/comics/${encodeURIComponent(comicSlug)}`)
  } catch (err) {
    console.error('Lỗi phân giải đường dẫn đọc truyện tương thích ngược:', err)
    router.replace(`/comics/${encodeURIComponent(comicParam)}`)
  }
})
</script>

<template>
  <div class="legacy-redirect-wrapper">
    <div class="redirect-card">
      <div class="redirect-spinner"></div>
      <p class="redirect-text">Đang chuyển đến chương truyện...</p>
    </div>
  </div>
</template>

<style scoped>
.legacy-redirect-wrapper {
  min-height: 60vh;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 40px 16px;
}

.redirect-card {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 16px;
  background: var(--color-surface, #1e293b);
  border: 1px solid var(--color-border, #334155);
  padding: 32px 48px;
  border-radius: 16px;
  color: var(--color-text-main, #f8fafc);
  box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.3);
}

.redirect-spinner {
  width: 40px;
  height: 40px;
  border: 3px solid rgba(255, 255, 255, 0.1);
  border-top-color: #3b82f6;
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

.redirect-text {
  font-size: 15px;
  font-weight: 500;
  color: var(--color-text-muted, #94a3b8);
}
</style>
