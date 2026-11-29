import '@fontsource-variable/vazirmatn'
import './styles.css'
import { createApp } from 'vue'
import App from './App.vue'
import router from './router'
import { initTelegram, refreshTelegram } from './tg'

// The Telegram helper script loads asynchronously (index.html); wait for it, but never longer than 3 s.
Promise.resolve(window.__tgReady).then(() => {
  refreshTelegram()
  initTelegram()
  createApp(App).use(router).mount('#app')
})
