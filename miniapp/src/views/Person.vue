<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import TopBar from '../components/TopBar.vue'
import Icon from '../components/Icon.vue'
import Sheet from '../components/Sheet.vue'
import Ledger from '../components/Ledger.vue'
import EntrySheet from '../components/EntrySheet.vue'
import NameSheet from '../components/NameSheet.vue'
import { api } from '../api'
import { store, refreshAll, toast } from '../store'
import { fmt, tone, ownerWord, ownerSentence } from '../format'
import { confirmDialog, copyText, shareLink } from '../tg'

const route = useRoute()
const router = useRouter()
const id = computed(() => Number(route.params.id))

const person = ref(null)
const rows = ref([])
const page = ref(1)
const pages = ref(1)
const loading = ref(true)
const error = ref('')
const sheet = ref(null) // add | sub | rename | more | invite
const inviteUrl = ref('')

async function load(p = 1) {
  try {
    const res = await api.get(`/people/${id.value}`, { page: p })
    person.value = res.person
    rows.value = p === 1 ? res.transactions.rows : [...rows.value, ...res.transactions.rows]
    page.value = res.transactions.page
    pages.value = res.transactions.pages
    error.value = ''
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}
onMounted(() => load())
watch(id, () => load())

const b = computed(() => person.value?.balance ?? 0)

async function saved(res) {
  sheet.value = null
  toast(`ثبت شد — مانده: ${fmt(res.balance)} تومان ${ownerWord(res.balance)}`)
  await Promise.all([load(), refreshAll()])
}

async function voidTx(r) {
  try {
    const res = await api.post(`/transactions/${r.id}/void`)
    toast(`لغو شد — مانده: ${fmt(res.balance)} تومان`)
    await Promise.all([load(), refreshAll()])
  } catch (e) {
    toast(e.message, 'err')
  }
}

async function renamed(p) {
  sheet.value = null
  person.value = { ...person.value, name: p.name }
  refreshAll()
  toast('نام تغییر کرد')
}

async function makeInvite() {
  try {
    inviteUrl.value = (await api.post(`/people/${id.value}/invite`)).url
    sheet.value = 'invite'
  } catch (e) {
    sheet.value = null
    toast(e.message, 'err')
  }
}

async function unlink() {
  sheet.value = null
  if (!(await confirmDialog(`اتصال ${person.value.name} قطع شود؟ دیگر حسابش را نمی‌بیند.`))) return
  await api.post(`/people/${id.value}/unlink`)
  toast('اتصال قطع شد')
  load()
  refreshAll()
}

async function toggleNotify() {
  const res = await api.post(`/people/${id.value}/update`, { notify: !person.value.notify })
  person.value = res.person
  toast(res.person.notify ? 'اعلان‌ها روشن شد' : 'اعلان‌ها خاموش شد')
  sheet.value = null
}

async function exportFile() {
  sheet.value = null
  try {
    await api.post('/export', { contact_id: id.value })
    toast('فایل اکسل در چت ربات ارسال شد')
  } catch (e) {
    toast(e.message, 'err')
  }
}

async function remove() {
  sheet.value = null
  if (!(await confirmDialog(`«${person.value.name}» حذف شود؟ تاریخچه نگه داشته می‌شود.`))) return
  await api.post(`/people/${id.value}/delete`)
  await refreshAll()
  toast('حذف شد')
  router.replace('/')
}

async function copyInvite() {
  await copyText(inviteUrl.value)
  toast('لینک کپی شد')
}
</script>

<template>
  <TopBar :title="person?.name || ''">
    <button v-if="person" class="icon-btn" aria-label="گزینه‌ها" @click="sheet = 'more'"><Icon name="more" /></button>
  </TopBar>

  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="loading" class="list" aria-busy="true"><div v-for="i in 3" :key="i" class="skeleton" /></div>

  <template v-else-if="person">
    <section class="hero">
      <div class="who">{{ person.linked ? `متصل به ${person.linked_name}` : 'مانده حساب' }}</div>
      <div class="big" :class="'t-' + tone(b)">
        {{ b === 0 ? 'تسویه' : fmt(b) }}<small v-if="b !== 0">تومان {{ ownerWord(b) }}</small>
      </div>
      <p class="sentence">{{ ownerSentence(person.name, b) }}</p>
    </section>

    <div class="actions">
      <button class="btn btn-accent grow" @click="sheet = 'add'"><Icon name="plus" />افزودن</button>
      <button class="btn btn-ghost grow" @click="sheet = 'sub'"><Icon name="minus" />کسر</button>
    </div>

    <template v-if="rows.length">
      <Ledger :rows="rows" can-void @void="voidTx" />
      <button v-if="page < pages" class="more-link" @click="load(page + 1)">نمایش قدیمی‌تر</button>
    </template>
    <div v-else class="empty">
      <strong>هنوز تراکنشی نیست</strong>
      با «افزودن» یا «کسر» اولین ردیف دفتر را بساز.
    </div>
  </template>

  <EntrySheet v-if="sheet === 'add' || sheet === 'sub'" :person="person" :type="sheet" @close="sheet = null" @saved="saved" />
  <NameSheet v-if="sheet === 'rename'" :person="person" @close="sheet = null" @saved="renamed" />

  <Sheet v-if="sheet === 'more'" :title="person.name" @close="sheet = null">
    <button class="menu-item" @click="sheet = 'rename'"><Icon name="edit" />تغییر نام</button>
    <button v-if="!person.linked" class="menu-item" @click="makeInvite"><Icon name="link" />لینک دعوت (دوستت حسابش را ببیند)</button>
    <template v-else>
      <button class="menu-item" @click="toggleNotify"><Icon name="bell" />اعلان به او: {{ person.notify ? 'روشن' : 'خاموش' }}</button>
      <button class="menu-item" @click="unlink"><Icon name="close" />قطع اتصال</button>
    </template>
    <button class="menu-item" @click="exportFile"><Icon name="sheet" />دریافت اکسل در چت ربات</button>
    <button class="menu-item danger" @click="remove"><Icon name="trash" />حذف شخص</button>
  </Sheet>

  <Sheet v-if="sheet === 'invite'" title="لینک دعوت" @close="sheet = null">
    <p class="muted" style="margin-bottom: 10px">این لینک را فقط برای خودش بفرست. ۷ روز اعتبار دارد و یک‌بار مصرف است. او فقط همین حساب را می‌بیند و برای ثبت پرداخت به تایید تو نیاز دارد.</p>
    <div class="linkbox">{{ inviteUrl }}</div>
    <div class="actions" style="padding: 14px 0 0">
      <button class="btn btn-accent grow" @click="shareLink(inviteUrl, `حساب ما در دفتر حساب: ${person.name}`)">ارسال در تلگرام</button>
      <button class="btn btn-ghost grow" @click="copyInvite">کپی لینک</button>
    </div>
  </Sheet>
</template>
