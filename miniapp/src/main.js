import '@fontsource-variable/vazirmatn'
import './styles.css'
import { createApp } from 'vue'
import App from './App.vue'
import router from './router'
import { initTelegram } from './tg'

initTelegram()
createApp(App).use(router).mount('#app')
