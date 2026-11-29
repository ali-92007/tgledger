<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './components/Icon.vue'
import { store, loadMe } from './store'
import { tg, currentScheme, paintChrome, initData } from './tg'

const route = useRoute()
const router = useRouter()
const fatal = ref('')

function applyTheme() {
  document.documentElement.dataset.theme = currentScheme()
  paintChrome(getComputedStyle(document.documentElement).getPropertyValue('--bg').trim())
}

const hasTabs = computed(() => !!route.meta.tab)
const tabs = computed(() => [
  { key: 'people', to: '/', label: 'دفتر', icon: 'people', badge: store.me?.pending || 0 },
  { key: 'plans', to: '/plans', label: 'اقساط', icon: 'calendar' },
  { key: 'feed', to: '/feed', label: 'تراکنش‌ها', icon: 'feed' },
  { key: 'shared', to: '/shared', label: 'نزد دیگران', icon: 'shared', badge: 0 },
])

onMounted(async () => {
  applyTheme()
  tg?.onEvent?.('themeChanged', applyTheme)
  window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', applyTheme)

  // Native Telegram back button on inner pages.
  if (tg?.BackButton) {
    tg.BackButton.onClick(() => router.back())
    router.afterEach((to) => (to.meta.tab ? tg.BackButton.hide() : tg.BackButton.show()))
  }
  try {
    await loadMe()
  } catch (e) {
    // 401 with no launch data = opened in a normal browser; with launch data the server's own reason is shown.
    fatal.value = e.status === 401 && !initData() ? 'برای استفاده، مینی‌اپ را از داخل ربات در تلگرام باز کن.' : e.message
  }
})
</script>

<template>
  <div v-if="fatal" class="empty" role="alert" style="padding-top: 120px">
    <strong>ورود ممکن نیست</strong>
    {{ fatal }}
  </div>
  <template v-else>
    <div class="shell" :class="{ 'no-tabs': !hasTabs }">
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
</style>
