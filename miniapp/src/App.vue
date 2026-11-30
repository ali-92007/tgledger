<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './components/Icon.vue'
import { api } from './api'
import { store, loadMe } from './store'
import { tg, currentScheme, paintChrome, initData } from './tg'

const route = useRoute()
const router = useRouter()
const fatal = ref('')
const checking = ref(true)
const authenticated = ref(false)
const loginError = ref('')
const botUsername = ref('')
const loginTarget = ref(null)
let widgetScript = null

function applyTheme() {
  document.documentElement.dataset.theme = currentScheme()
  paintChrome(getComputedStyle(document.documentElement).getPropertyValue('--bg').trim())
}

const hasTabs = computed(() => !!route.meta.tab)
const tabs = computed(() => [
  { key: 'people', to: '/', label: 'خانه', icon: 'home', badge: store.me?.pending || 0 },
  { key: 'plans', to: '/plans', label: 'اقساط', icon: 'calendar' },
  { key: 'feed', to: '/feed', label: 'تراکنش‌ها', icon: 'feed' },
  { key: 'shared', to: '/shared', label: 'نزد دیگران', icon: 'shared', badge: 0 },
])

async function setupLogin() {
  try {
    const config = await api.get('/auth/config')
    botUsername.value = (config.bot_username || '').replace(/^@/, '')
    if (!botUsername.value) {
      loginError.value = 'نام کاربری ربات برای ورود مرورگری تنظیم نشده است.'
      return
    }

    await nextTick()
    if (!loginTarget.value || widgetScript) return
    window.onTelegramAuth = async (user) => {
      loginError.value = ''
      try {
        await api.post('/auth/telegram', user)
        await loadMe()
        authenticated.value = true
      } catch (e) {
        loginError.value = e.message
      }
    }
    widgetScript = document.createElement('script')
    widgetScript.src = 'https://telegram.org/js/telegram-widget.js?22'
    widgetScript.async = true
    widgetScript.dataset.telegramLogin = botUsername.value
    widgetScript.dataset.size = 'large'
    widgetScript.dataset.userpic = 'false'
    widgetScript.dataset.onauth = 'onTelegramAuth(user)'
    widgetScript.onerror = () => {
      loginError.value = 'بارگذاری ورود تلگرام ناموفق بود. اتصال به telegram.org را بررسی کن.'
    }
    loginTarget.value.replaceChildren(widgetScript)
  } catch (e) {
    loginError.value = e.message
  }
}

async function logout() {
  try {
    await api.post('/auth/logout')
    authenticated.value = false
    store.me = null
    store.people = null
    widgetScript?.remove()
    widgetScript = null
    await setupLogin()
  } catch (e) {
    fatal.value = e.message
  }
}

onMounted(async () => {
  applyTheme()
  tg?.onEvent?.('themeChanged', applyTheme)
  window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', applyTheme)

  // Telegram may reopen the mini app at its previously selected tab; always start at the overview.
  if (route.meta.tab && route.path !== '/') {
    await router.replace('/')
  }

  // Native Telegram back button on inner pages.
  if (tg?.BackButton) {
    tg.BackButton.onClick(() => router.back())
    router.afterEach((to) => (to.meta.tab ? tg.BackButton.hide() : tg.BackButton.show()))
    route.meta.tab ? tg.BackButton.hide() : tg.BackButton.show()
  }
  try {
    await loadMe()
    authenticated.value = true
  } catch (e) {
    if (e.status === 401 && !initData()) {
      checking.value = false
      await setupLogin()
    } else {
      fatal.value = e.message
    }
  } finally {
    checking.value = false
  }
})

onBeforeUnmount(() => {
  widgetScript?.remove()
  delete window.onTelegramAuth
})
</script>

<template>
  <div v-if="checking" class="empty" style="padding-top: 120px">در حال بررسی ورود...</div>
  <div v-else-if="fatal" class="empty" role="alert" style="padding-top: 120px">
    <strong>ورود ممکن نیست</strong>
    {{ fatal }}
  </div>
  <section v-else-if="!authenticated" class="login-page" aria-labelledby="login-title">
    <div class="login-card">
      <div class="login-mark"><Icon name="people" /></div>
      <h1 id="login-title">ورود به TgLedger</h1>
      <p>برای مشاهده‌ی دفتر شخصی‌ات، با حساب تلگرام وارد شو.</p>
      <div ref="loginTarget" class="telegram-login" />
      <p v-if="loginError" class="err" role="alert">{{ loginError }}</p>
      <small>ورود امن با تأیید رسمی تلگرام انجام می‌شود.</small>
    </div>
  </section>
  <template v-else>
    <div class="shell" :class="{ 'no-tabs': !hasTabs }">
      <div v-if="store.me?.browser_session" class="session-bar">
        <span>{{ store.me.user.name }}</span>
        <button type="button" @click="logout">خروج</button>
      </div>
      <router-view />
    </div>

    <nav v-if="hasTabs" class="tabbar" aria-label="بخش‌ها">
      <div class="tabbar-in">
        <router-link v-for="t in tabs" :key="t.key" :to="t.to" class="tab" :class="{ on: route.meta.tab === t.key }" :aria-current="route.meta.tab === t.key ? 'page' : undefined">
          <Icon :name="t.icon" />
          {{ t.label }}
          <span v-if="t.badge" class="badge">{{ t.badge }}</span>
        </router-link>
      </div>
    </nav>

    <div v-if="store.toast" class="toast" :class="store.toast.tone" role="status">{{ store.toast.message }}</div>
  </template>
</template>

<style>
a.tab {
  text-decoration: none;
}
.login-page {
  display: grid;
  min-height: 100vh;
  min-height: 100dvh;
  place-items: center;
  padding: 24px;
}
.login-card {
  width: min(100%, 380px);
  padding: 30px 22px;
  border: 1px solid var(--line);
  border-radius: 22px;
  background: var(--surface);
  text-align: center;
  box-shadow: 0 16px 48px rgba(19, 28, 51, 0.08);
}
.login-mark {
  display: grid;
  width: 58px;
  height: 58px;
  margin: 0 auto 14px;
  place-items: center;
  border-radius: 18px;
  background: var(--credit-soft);
  color: var(--credit);
}
.login-mark svg {
  width: 30px;
  height: 30px;
}
.login-card h1 {
  font-size: 20px;
}
.login-card p {
  margin-top: 8px;
  color: var(--muted);
}
.telegram-login {
  display: flex;
  min-height: 54px;
  margin: 22px 0 10px;
  justify-content: center;
}
.login-card small {
  display: block;
  margin-top: 16px;
  color: var(--muted);
}
.session-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 8px 18px;
  color: var(--muted);
  font-size: 12px;
}
.session-bar button {
  padding: 4px 10px;
  border-radius: 9px;
  background: var(--surface);
  color: var(--debt);
}
</style>
