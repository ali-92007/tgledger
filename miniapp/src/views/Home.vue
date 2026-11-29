<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import EntrySheet from '../components/EntrySheet.vue'
import NameSheet from '../components/NameSheet.vue'
import { store, refreshAll, toast } from '../store'
import { fmt, compact, tone, ownerWord, initial } from '../format'

const router = useRouter()
const q = ref('')
const sheet = ref(null)
const error = ref('')

onMounted(async () => {
  try {
    await refreshAll()
  } catch (e) {
    error.value = e.message
  }
})

const s = computed(() => store.me?.summary)
const people = computed(() => store.people || [])
const filtered = computed(() => {
  const t = q.value.trim()
  return t ? people.value.filter((p) => p.name.includes(t)) : people.value
})
const net = computed(() => s.value?.net ?? 0)

function openEntry() {
  if (!people.value.length) sheet.value = 'person'
  else sheet.value = 'entry'
}

async function saved(res) {
  sheet.value = null
  toast(`ثبت شد — مانده ${res.person.name}: ${fmt(res.balance)} تومان`)
  refreshAll()
}

function personCreated(p) {
  sheet.value = null
  toast(`${p.contact_type === 'organization' ? 'سازمان' : 'شخص'} «${p.name}» اضافه شد`)
  router.push(`/people/${p.id}`)
}
</script>

<template>
  <section class="scale" aria-label="وضعیت کلی">
    <div class="scale-ends">
      <div class="scale-end credit">
        <div class="lbl">طلب من</div>
        <div class="num t-credit">{{ s ? compact(s.receivable) : '—' }}</div>
        <div class="unit">تومان</div>
      </div>
      <div class="scale-end debt">
        <div class="lbl">بدهی من</div>
        <div class="num t-debt">{{ s ? compact(s.payable) : '—' }}</div>
        <div class="unit">تومان</div>
      </div>
    </div>
    <div class="beam" role="img" :aria-label="`طلب ${fmt(s?.receivable)} و بدهی ${fmt(s?.payable)} تومان`">
      <template v-if="s && (s.receivable || s.payable)">
        <span v-if="s.receivable" class="credit" :style="{ flexGrow: s.receivable }" />
        <span v-if="s.payable" class="debt" :style="{ flexGrow: s.payable }" />
      </template>
      <span v-else class="empty" />
    </div>
    <p v-if="s" class="net-line">
      خالص:
      <b :class="'t-' + tone(net)">{{ net === 0 ? 'تسویه' : `${fmt(net)} تومان ${ownerWord(net)}` }}</b>
    </p>
  </section>

  <router-link v-if="store.me?.pending" to="/approvals" class="banner" style="text-decoration: none; color: inherit">
    <span class="dot" />
    {{ fmt(store.me.pending) }} اعلام پرداخت منتظر تایید توست
    <span class="go"><Icon name="back" style="width: 18px; height: 18px; transform: scaleX(-1)" /></span>
  </router-link>

  <div v-if="people.length > 6" class="search">
    <input v-model="q" type="search" placeholder="جستجوی اسم" aria-label="جستجوی اسم" />
  </div>

  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>

  <div v-if="store.people === null && !error" class="list" aria-busy="true">
    <div v-for="i in 4" :key="i" class="skeleton" />
  </div>

  <div v-else-if="!people.length && !error" class="empty">
    <strong>دفترت خالی است</strong>
    اولین شخص یا سازمان را اضافه کن تا بدهی و طلب‌ها را ثبت کنی.
    <div><button class="btn btn-accent" @click="sheet = 'person'"><Icon name="plus" />افزودن شخص</button></div>
  </div>

  <div v-else-if="people.length" class="list">
    <button v-for="p in filtered" :key="p.id" class="row" @click="router.push(`/people/${p.id}`)">
      <span class="avatar" :class="tone(p.balance)">{{ initial(p.name) }}</span>
      <span class="who">
        <span class="name" style="display: block">{{ p.name }}</span>
        <span class="sub">
          <Icon v-if="p.linked" name="chain" />
          <template v-if="p.contact_type === 'organization'">سازمان · {{ fmt(p.member_count) }} عضو</template>
          <template v-else>{{ p.linked ? 'متصل' : '' }}{{ p.linked && p.tx_count ? ' · ' : '' }}{{ p.tx_count ? `${fmt(p.tx_count)} تراکنش` : p.linked ? '' : 'بدون تراکنش' }}</template>
        </span>
      </span>
      <span class="amt">
        <span class="n" :class="'t-' + tone(p.balance)" style="display: block">{{ p.balance ? compact(p.balance) : '—' }}</span>
        <span class="w">{{ ownerWord(p.balance) }}</span>
      </span>
    </button>
    <p v-if="!filtered.length" class="empty" style="padding: 28px">نتیجه‌ای پیدا نشد.</p>
  </div>

  <div v-if="people.length" style="padding: 16px 18px 0">
    <button class="btn btn-ghost" style="width: 100%" @click="sheet = 'person'"><Icon name="plus" />شخص جدید</button>
  </div>

  <button class="fab" @click="openEntry"><Icon name="plus" />ثبت</button>

  <EntrySheet v-if="sheet === 'entry'" :people="people" @close="sheet = null" @saved="saved" />
  <NameSheet v-if="sheet === 'person'" @close="sheet = null" @saved="personCreated" />
</template>
