<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import TopBar from '../components/TopBar.vue'
import Icon from '../components/Icon.vue'
import Ledger from '../components/Ledger.vue'
import EntrySheet from '../components/EntrySheet.vue'
import { api } from '../api'
import { toast } from '../store'
import { fmt, friendTone, friendWord, friendSentence } from '../format'
import { confirmDialog } from '../tg'

const route = useRoute()
const router = useRouter()
const id = computed(() => Number(route.params.id))

const account = ref(null)
const rows = ref([])
const page = ref(1)
const pages = ref(1)
const loading = ref(true)
const error = ref('')
const claiming = ref(false)

async function load(p = 1) {
  try {
    const res = await api.get(`/shared/${id.value}`, { page: p })
    account.value = res.account
    rows.value = p === 1 ? res.transactions.rows : [...rows.value, ...res.transactions.rows]
    page.value = res.transactions.page
    pages.value = res.transactions.pages
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}
onMounted(() => load())

const b = computed(() => account.value?.balance ?? 0)

function claimed() {
  claiming.value = false
  toast('ارسال شد. بعد از تایید او در حسابت ثبت می‌شود.')
}

async function leave() {
  if (!(await confirmDialog('از این حساب مشترک خارج شوی؟ دیگر مانده را نمی‌بینی.'))) return
  try {
    await api.post(`/shared/${id.value}/leave`)
    toast('از اشتراک خارج شدی')
    router.replace('/shared')
  } catch (e) {
    toast(e.message, 'err')
  }
}
</script>

<template>
  <TopBar :title="account?.owner.name || ''" back="/shared">
    <button v-if="account" class="icon-btn" aria-label="خروج از اشتراک" @click="leave"><Icon name="close" /></button>
  </TopBar>

  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="loading" class="list" aria-busy="true"><div v-for="i in 3" :key="i" class="skeleton" /></div>

  <template v-else-if="account">
    <section class="hero">
      <div class="who">حساب من با {{ account.owner.name }}</div>
      <div class="big" :class="'t-' + friendTone(b)">
        {{ b === 0 ? 'تسویه' : fmt(b) }}<small v-if="b !== 0">تومان {{ friendWord(b) }}</small>
      </div>
      <p class="sentence">{{ friendSentence(account.owner.name, b) }}</p>
    </section>

    <div class="actions">
      <button class="btn btn-accent grow" @click="claiming = true"><Icon name="check" />پرداخت کردم</button>
    </div>
    <p class="muted" style="padding: 0 18px; font-size: 13px">اعلام پرداخت بعد از تایید {{ account.owner.name }} در حساب ثبت می‌شود.</p>

    <template v-if="rows.length">
      <Ledger :rows="rows" friend />
      <button v-if="page < pages" class="more-link" @click="load(page + 1)">نمایش قدیمی‌تر</button>
    </template>
    <div v-else class="empty"><strong>هنوز تراکنشی نیست</strong></div>
  </template>

  <EntrySheet v-if="claiming" mode="claim" :person="{ id }" @close="claiming = false" @saved="claimed" />
</template>
