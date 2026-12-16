import { createApp } from 'vue'
import { createPinia } from 'pinia'
import router from './router'
import { useAuthStore } from './stores/auth'
import { onSessionEnded } from './services/httpClient'
import App from './App.vue'
import '@fortawesome/fontawesome-free/css/all.min.css'
import './styles/main.css'
import './styles/mobile.css'

const app = createApp(App)

app.config.errorHandler = (err, _instance, info) => {
  console.error('[ComicAI Runtime Error]:', err, info)
}

app.use(createPinia())
app.use(router)

const authStore = useAuthStore()
onSessionEnded(() => {
  if (authStore.endSession()) {
    router.push({ name: 'login', query: { expired: '1', redirect: router.currentRoute.value.fullPath } })
  }
})

app.mount('#app')
