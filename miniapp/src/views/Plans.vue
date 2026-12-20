<script setup>
import { computed, onMounted, ref, watch } from 'vue'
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
const sectionSummary = ref({
  receive: { remaining: 0, paid: 0, total: 0, remaining_n: 0, paid_n: 0, active_count: 0, next_installment_amount: 0 },
  pay: { remaining: 0, paid: 0, total: 0, remaining_n: 0, paid_n: 0, active_count: 0, next_installment_amount: 0 },
})
const activeSection = ref('receive')
const accountScope = ref('personal')
const error = ref('')
const sheet = ref(false)
const busy = ref(0)
const expandedId = ref(null)
const editPlan = ref(null)
let loadSequence = 0

async function load() {
  const sequence = ++loadSequence
  try {
    const [p, s, u] = await Promise.all([
      api.get('/plans', { scope: accountScope.value }),
      api.get('/shared-plans', { scope: accountScope.value }),
      api.get('/upcoming', { scope: accountScope.value }),
    ])
    if (sequence !== loadSequence) return
    mine.value = p.plans
    totals.value = { to_receive: p.to_receive, to_pay: p.to_pay }
    shared.value = s.plans
    for (const side of ['receive', 'pay']) {
      sectionSummary.value[side] = Object.fromEntries(
        Object.keys(sectionSummary.value[side]).map((key) => [
          key,
          (p.summary?.[side]?.[key] || 0) + (s.summary?.[side]?.[key] || 0),
        ]),
      )
    }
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
watch(accountScope, load)

const people = computed(() => store.people || [])
const soon = computed(() =>
  [...upcoming.value.mine, ...upcoming.value.shared]
    .filter((i) => i.side === activeSection.value)
    .sort((a, b) => a.due.localeCompare(b.due))
    .slice(0, 8),
)
const receivePlans = computed(() => [
  ...(mine.value || []).filter((p) => p.side === 'receive').map((p) => ({ ...p, friend: false })),
  ...(shared.value || []).filter((p) => p.side === 'receive').map((p) => ({ ...p, friend: true })),
])
const payPlans = computed(() => [
  ...(mine.value || []).filter((p) => p.side === 'pay').map((p) => ({ ...p, friend: false })),
  ...(shared.value || []).filter((p) => p.side === 'pay').map((p) => ({ ...p, friend: true })),
])
const active = computed(() => (activeSection.value === 'receive' ? receivePlans.value : payPlans.value).filter((p) => !p.closed))
const done = computed(() => (activeSection.value === 'receive' ? receivePlans.value : payPlans.value).filter((p) => p.closed))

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

function togglePlan(p) {
  const key = `${p.friend ? 'shared-' : 'mine-'}${p.id}`
  expandedId.value = expandedId.value === key ? null : key
}

function planKey(p) {
  return `${p.friend ? 'shared-' : 'mine-'}${p.id}`
}

async function quickPay(p) {
  if (!p.next_part_id) return
  busy.value = p.next_part_id
  try {
    await api.post(`/installments/${p.next_part_id}/${p.friend ? 'claim' : 'paid'}`)
    toast(p.friend ? 'برای تایید ارسال شد' : 'قسط پرداخت شد')
    await load()
  } catch (e) {
    toast(e.message, 'err')
  } finally {
    busy.value = 0
  }
}

function openEdit(p) {
  if (p.friend) return
  editPlan.value = p
}

async function planEdited(plan) {
  editPlan.value = null
  toast('ویرایش شد')
  await load()
  expandedId.value = planKey(plan)
}
</script>

<template>
  <p class="page-title">اقساط، وام و چک</p>
  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="mine === null" class="list" aria-busy="true"><div v-for="i in 3" :key="i" class="skeleton" /></div>

  <template v-else>
    <div class="plan-tabs" role="tablist" aria-label="حوزه حساب اقساط">
      <button type="button" role="tab" :class="{ on: accountScope === 'personal' }" :aria-selected="accountScope === 'personal'" @click="accountScope = 'personal'">
        <span>حساب من</span>
        <small>وام‌ها و چک‌های شخصی</small>
      </button>
      <button type="button" role="tab" :class="{ on: accountScope === 'family' }" :aria-selected="accountScope === 'family'" @click="accountScope = 'family'">
        <span>حساب‌های خانوادگی</span>
        <small>مثل حساب پدر، جداگانه</small>
      </button>
    </div>

    <div class="plan-tabs" role="tablist" aria-label="نوع وام">
      <button type="button" role="tab" :class="{ on: activeSection === 'receive' }" :aria-selected="activeSection === 'receive'" @click="activeSection = 'receive'">
        <span>وام‌های داده‌شده</span>
        <small>طلب من و پول‌های دریافتی</small>
      </button>
      <button type="button" role="tab" :class="{ on: activeSection === 'pay' }" :aria-selected="activeSection === 'pay'" @click="activeSection = 'pay'">
        <span>وام‌های من</span>
        <small>بدهی‌ها و پرداخت‌ها</small>
      </button>
    </div>

    <div class="pl-totals section-summary">
      <div :class="activeSection === 'receive' ? 't-credit' : 't-debt'">
        <small>ماندهٔ این بخش</small>
        <b>{{ compact(sectionSummary[activeSection].remaining) }}</b>
      </div>
      <div>
        <small>اقساط پرداخت/دریافت‌شده</small>
        <b>{{ fmt(sectionSummary[activeSection].paid_n) }} / {{ fmt(sectionSummary[activeSection].paid_n + sectionSummary[activeSection].remaining_n) }}</b>
      </div>
      <div>
        <small>مبلغ اقساط باقی‌ماندهٔ ماهانه/نزدیک</small>
        <b>{{ compact(sectionSummary[activeSection].next_installment_amount) }}</b>
      </div>
      <div>
        <small>تعداد اقساط باقی‌مانده</small>
        <b>{{ num(sectionSummary[activeSection].remaining_n) }}</b>
      </div>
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

    <h3 class="sec">{{ activeSection === 'receive' ? 'وام‌های داده‌شده / طلب من' : 'وام‌ها و چک‌های من / بدهی من' }}</h3>
    <div v-if="!active.length" class="empty">
      <strong>{{ activeSection === 'receive' ? 'هیچ طلب قسطی ثبت نشده' : 'هیچ بدهی قسطی ثبت نشده' }}</strong>
      این بخش فقط وام‌ها و اقساط {{ activeSection === 'receive' ? 'داده‌شده به دیگران' : 'متعلقه به خودت' }} را نشان می‌دهد.
    </div>
    <div v-else class="list">
      <div v-for="p in active" :key="(p.friend ? 's-' : 'm-') + p.id" class="plan-card" :class="{ expanded: expandedId === planKey(p) }">
        <button type="button" class="row plan plan-card-head" @click="togglePlan(p)">
          <span class="plan-ico">{{ kindIcon[p.kind] }}</span>
          <span class="who">
            <span class="name" style="display: block">{{ p.title }}</span>
            <span class="sub">
              {{ p.kind_label }} · {{ p.friend ? 'صاحب حساب: ' + p.owner : (p.contact_name || 'بدون طرف حساب') }}
              · {{ num(p.paid_n) }} پرداخت‌شده از {{ num(p.n_parts) }}
            </span>
            <span v-if="p.next_due" class="sub">سررسید بعدی {{ p.next_due.label }}</span>
            <span class="bar"><i :style="{ width: pct(p) + '%' }" :class="p.side === 'receive' ? 'cr' : 'db'" /></span>
          </span>
          <span class="amt">
            <span class="n" :class="p.side === 'receive' ? 't-credit' : 't-debt'" style="display: block">{{ compact(p.remaining) }}</span>
            <span class="w">{{ pct(p) }}٪ پرداخت‌شده</span>
          </span>
        </button>
        <div v-if="expandedId === planKey(p)" class="plan-expanded">
          <div class="plan-expanded-info">
            <span><small>پرداخت‌شده</small><b>{{ num(p.paid_n) }} از {{ num(p.n_parts) }}</b></span>
            <span><small>قسط بعدی</small><b>{{ fmt(p.next_installment_amount) }} تومان</b></span>
            <span><small>مانده</small><b :class="p.side === 'receive' ? 't-credit' : 't-debt'">{{ fmt(p.remaining) }} تومان</b></span>
          </div>
          <div class="actions plan-card-actions">
            <button class="btn btn-accent grow" :disabled="busy === p.next_part_id || !p.next_part_id" @click="quickPay(p)">
              <Icon name="check" />{{ p.friend ? 'پرداخت کردم' : p.side === 'receive' ? 'دریافت شد' : 'پرداخت کردم' }}
            </button>
            <button class="btn btn-ghost grow" @click="router.push(p.friend ? `/shared-plans/${p.id}` : `/plans/${p.id}`)">
              <Icon name="calendar" />لیست اقساط
            </button>
            <button v-if="!p.friend" class="btn btn-ghost grow" @click="openEdit(p)">
              <Icon name="edit" />ویرایش
            </button>
          </div>
        </div>
      </div>
    </div>

    <template v-if="done.length">
      <h3 class="sec">تسویه‌شده</h3>
      <div class="list">
        <button v-for="p in done" :key="(p.friend ? 's-' : 'm-') + p.id" class="row plan done" @click="router.push(p.friend ? `/shared-plans/${p.id}` : `/plans/${p.id}`)">
          <span class="plan-ico">{{ kindIcon[p.kind] }}</span>
          <span class="who"><span class="name" style="display: block">{{ p.title }}</span><span class="sub">{{ fmt(p.total) }} تومان · {{ num(p.n_parts) }} قسط</span></span>
          <Icon name="check" />
        </button>
      </div>
    </template>
  </template>

  <PlanSheet v-if="sheet" :people="people" @close="sheet = false" @saved="created" />
  <PlanSheet v-if="editPlan" :people="people" :plan="editPlan" @close="editPlan = null" @saved="planEdited" />
</template>

<style scoped>
.plan-card {
  overflow: hidden;
  border: 1px solid var(--line);
  border-radius: 14px;
  background: var(--surface);
}
.plan-card + .plan-card {
  margin-top: 8px;
}
.plan-card.expanded {
  border-color: color-mix(in srgb, var(--accent) 55%, var(--line));
  box-shadow: 0 8px 24px rgba(19, 28, 51, 0.07);
}
.plan-card-head {
  width: 100%;
  border: 0;
  border-radius: 0;
  background: transparent;
  text-align: right;
}
.plan-expanded {
  border-top: 1px solid var(--line);
  padding: 12px 14px 14px;
}
.plan-expanded-info {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 8px;
  margin-bottom: 10px;
}
.plan-expanded-info span {
  display: grid;
  gap: 2px;
  min-width: 0;
  text-align: center;
}
.plan-expanded-info small {
  color: var(--muted);
  font-size: 11px;
}
.plan-expanded-info b {
  font-size: 13px;
}
.plan-card-actions {
  display: grid;
  grid-template-columns: 1fr 1fr;
  padding: 0;
}
.plan-card-actions .btn:last-child:nth-child(3) {
  grid-column: 1 / -1;
}
</style>
