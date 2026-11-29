<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import PlanSheet from '../components/PlanSheet.vue'
import { api } from '../api'
import { store, loadPeople, toast } from '../store'
import { compact, fmt, num, kindIcon } from '../format'

const router = useRouter()
const mine = ref(null)
const shared = ref([])
const upcoming = ref({ mine: [], shared: [] })
const totals = ref({ to_receive: 0, to_pay: 0 })
const error = ref('')
const sheet = ref(false)
const busy = ref(0)

async function load() {
  try {
    const [p, s, u] = await Promise.all([api.get('/plans'), api.get('/shared-plans'), api.get('/upcoming')])
    mine.value = p.plans
    totals.value = { to_receive: p.to_receive, to_pay: p.to_pay }
    shared.value = s.plans
    upcoming.value = u
    error.value = ''
  } catch (e) {
    error.value = e.message
  }
}
onMounted(async () => {
  if (store.people === null) loadPeople().catch(() => {})
  load()
})

const people = computed(() => store.people || [])
const soon = computed(() =>
  [...upcoming.value.mine, ...upcoming.value.shared].sort((a, b) => a.due.localeCompare(b.due)).slice(0, 8),
)
const active = computed(() => (mine.value || []).filter((p) => !p.closed))
const done = computed(() => (mine.value || []).filter((p) => p.closed))

const dayText = (d) => (d === 0 ? 'امروز' : d === 1 ? 'فردا' : d > 0 ? `${num(d)} روز دیگر` : `${num(-d)} روز گذشته`)
const pct = (p) => Math.round((p.paid / Math.max(1, p.total)) * 100)

async function act(i) {
  busy.value = i.id
  try {
    await api.post(`/installments/${i.id}/${i.friend ? 'claim' : 'paid'}`)
    toast(i.friend ? 'برای تایید ارسال شد' : 'ثبت شد')
    await load()
  } catch (e) {
    toast(e.message, 'err')
  } finally {
    busy.value = 0
  }
}

async function created(plan) {
  sheet.value = false
  toast('ثبت شد')
  await load()
  router.push(`/plans/${plan.id}`)
}
</script>

<template>
  <p class="page-title">اقساط، وام و چک</p>
  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="mine === null" class="list" aria-busy="true"><div v-for="i in 3" :key="i" class="skeleton" /></div>

  <template v-else>
    <div class="pl-totals">
      <div class="t-credit"><small>اقساط طلب من</small><b>{{ compact(totals.to_receive) }}</b></div>
      <div class="t-debt"><small>اقساط بدهی من</small><b>{{ compact(totals.to_pay) }}</b></div>
    </div>

    <div class="actions"><button class="btn btn-accent grow" @click="sheet = true"><Icon name="plus" />قسط / وام / چک جدید</button></div>

    <template v-if="soon.length">
      <h3 class="sec">سررسیدهای نزدیک</h3>
      <div class="list">
        <div v-for="i in soon" :key="(i.friend ? 's' : 'm') + i.id" class="due" :class="{ late: i.days < 0, today: i.days === 0 }">
          <button class="due-main" @click="router.push(i.friend ? `/shared-plans/${i.plan_id}` : `/plans/${i.plan_id}`)">
            <span class="due-day">{{ dayText(i.days) }}<small>{{ i.label }}</small></span>
            <span class="due-what">
              {{ i.title }}<small v-if="i.n_parts > 1"> · قسط {{ num(i.seq) }} از {{ num(i.n_parts) }}</small>
              <small v-if="i.contact_name"> · {{ i.contact_name }}</small>
              <small v-if="i.status === 'claimed'"> · منتظر تایید</small>
            </span>
            <span class="due-amt" :class="i.side === 'receive' ? 't-credit' : 't-debt'">{{ compact(i.amount) }}<small>{{ i.side === 'receive' ? 'دریافتی' : 'پرداختی' }}</small></span>
          </button>
          <button v-if="!i.friend || i.can_claim" class="due-act" :disabled="busy === i.id" @click="act(i)">
            <Icon name="check" />{{ i.friend ? 'پرداخت کردم' : i.side === 'receive' ? 'دریافت شد' : 'پرداخت کردم' }}
          </button>
        </div>
      </div>
    </template>

    <h3 class="sec">مال من</h3>
    <div v-if="!active.length" class="empty">
      <strong>هنوز چیزی ثبت نشده</strong>
      وام، چک یا قرضی که داده‌ای یا گرفته‌ای را با اقساطش ثبت کن؛ سررسیدها در ربات یادآوری می‌شوند.
    </div>
    <div v-else class="list">
      <button v-for="p in active" :key="p.id" class="row plan" @click="router.push(`/plans/${p.id}`)">
        <span class="plan-ico">{{ kindIcon[p.kind] }}</span>
        <span class="who">
          <span class="name" style="display: block">{{ p.title }}</span>
          <span class="sub">{{ p.kind_label }}{{ p.contact_name ? ' · ' + p.contact_name : '' }} · {{ num(p.paid_n) }} از {{ num(p.n_parts) }} قسط<template v-if="p.next_due"> · بعدی {{ p.next_due.label }}</template></span>
          <span class="bar"><i :style="{ width: pct(p) + '%' }" :class="p.side === 'receive' ? 'cr' : 'db'" /></span>
        </span>
        <span class="amt">
          <span class="n" :class="p.side === 'receive' ? 't-credit' : 't-debt'" style="display: block">{{ compact(p.remaining) }}</span>
          <span class="w">{{ p.side === 'receive' ? 'مانده طلب' : 'مانده بدهی' }}</span>
        </span>
      </button>
    </div>

    <template v-if="shared.length">
      <h3 class="sec">ثبت‌شده توسط دیگران برای من</h3>
      <div class="list">
        <button v-for="p in shared" :key="'s' + p.id" class="row plan" @click="router.push(`/shared-plans/${p.id}`)">
          <span class="plan-ico">{{ kindIcon[p.kind] }}</span>
          <span class="who">
            <span class="name" style="display: block">{{ p.title }}</span>
            <span class="sub">{{ p.owner }} · {{ num(p.paid_n) }} از {{ num(p.n_parts) }} قسط<template v-if="p.next_due"> · بعدی {{ p.next_due.label }}</template></span>
            <span class="bar"><i :style="{ width: pct(p) + '%' }" :class="p.side === 'receive' ? 'cr' : 'db'" /></span>
          </span>
          <span class="amt">
            <span class="n" :class="p.side === 'receive' ? 't-credit' : 't-debt'" style="display: block">{{ compact(p.remaining) }}</span>
            <span class="w">{{ p.side === 'receive' ? 'طلب من' : 'باید بپردازم' }}</span>
          </span>
        </button>
      </div>
    </template>

    <template v-if="done.length">
      <h3 class="sec">تسویه‌شده</h3>
      <div class="list">
        <button v-for="p in done" :key="p.id" class="row plan done" @click="router.push(`/plans/${p.id}`)">
          <span class="plan-ico">{{ kindIcon[p.kind] }}</span>
          <span class="who"><span class="name" style="display: block">{{ p.title }}</span><span class="sub">{{ fmt(p.total) }} تومان · {{ num(p.n_parts) }} قسط</span></span>
          <Icon name="check" />
        </button>
      </div>
    </template>
  </template>

  <PlanSheet v-if="sheet" :people="people" @close="sheet = false" @saved="created" />
</template>
