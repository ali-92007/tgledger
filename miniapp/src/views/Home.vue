<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import EntrySheet from '../components/EntrySheet.vue'
import NameSheet from '../components/NameSheet.vue'
import PlanSheet from '../components/PlanSheet.vue'
import IssuerProfileSheet from '../components/IssuerProfileSheet.vue'
import { api } from '../api'
import { store, refreshAll, toast } from '../store'
import { compact, fmt, num, tone, ownerWord, friendTone, friendWord, initial, jalaliToday } from '../format'

const router = useRouter()
const q = ref('')
const balanceSide = ref('receive')
const sheet = ref(null)
const issuerProfileOpen = ref(false)
const error = ref('')
const loading = ref(true)
const plans = ref(null)
const sharedPlans = ref(null)
const upcoming = ref({ mine: [], shared: [] })
const accounts = ref(null)
const transactions = ref([])
const accountScope = ref('personal')
const flowMonth = ref((() => {
  const { y, m } = jalaliToday()
  return `${y}-${String(m).padStart(2, '0')}`
})())
const flowScope = ref('personal')
const monthlyFlow = ref(null)
const flowError = ref('')
const flowLoading = ref(false)
let flowRequestId = 0

const people = computed(() => store.people || [])
const filteredPeople = computed(() => {
  const query = q.value.trim()
  return people.value
    .filter((p) => (p.account_scope || 'personal') === accountScope.value)
    .filter((p) => !query || p.name.includes(query))
})
const priorityBalances = computed(() =>
  people.value
    .filter((person) => (person.account_scope || 'personal') === 'personal')
    .filter((person) => balanceSide.value === 'receive' ? Number(person.balance) > 0 : Number(person.balance) < 0)
    .sort((a, b) => Math.abs(Number(b.balance)) - Math.abs(Number(a.balance)))
    .slice(0, 3),
)
const summaries = computed(() => {
  const personal = store.me?.summary || {}
  const installment = {}
  for (const side of ['receive', 'pay']) {
    const own = plans.value?.summary?.[side] || {}
    const shared = sharedPlans.value?.summary?.[side] || {}
    installment[side] = {
      remaining: (own.remaining || 0) + (shared.remaining || 0),
      remaining_n: (own.remaining_n || 0) + (shared.remaining_n || 0),
      paid_n: (own.paid_n || 0) + (shared.paid_n || 0),
      active_count: (own.active_count || 0) + (shared.active_count || 0),
    }
  }
  let sharedReceive = 0
  let sharedPay = 0
  for (const account of accounts.value || []) {
    if (account.balance < 0) sharedReceive += -account.balance
    else sharedPay += account.balance
  }
  return {
    personal,
    installment,
    shared: { receive: sharedReceive, pay: sharedPay },
  }
})

const upcomingItems = computed(() =>
  [...upcoming.value.mine, ...upcoming.value.shared]
    .sort((a, b) => a.due.localeCompare(b.due))
    .slice(0, 4),
)

const dayText = (days) => (days === 0 ? 'امروز' : days === 1 ? 'فردا' : days > 0 ? `${num(days)} روز` : `${num(-days)} روز گذشته`)

async function load() {
  loading.value = true
  try {
    const [planData, sharedPlanData, dueData, sharedData, txData] = await Promise.all([
      api.get('/plans', { scope: accountScope.value }),
      api.get('/shared-plans', { scope: accountScope.value }),
      api.get('/upcoming', { scope: accountScope.value }),
      api.get('/shared'),
      api.get('/transactions', { per: 5, account_scope: accountScope.value }),
    ])
    plans.value = planData
    sharedPlans.value = sharedPlanData
    upcoming.value = dueData
    accounts.value = sharedData.accounts
    transactions.value = txData.rows
    error.value = ''
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function loadMonthlyFlow() {
  const requestId = ++flowRequestId
  flowLoading.value = true
  flowError.value = ''
  try {
    const result = await api.get('/monthly-flow', {
      month: flowMonth.value,
      account_scope: flowScope.value,
    })
    if (requestId === flowRequestId) monthlyFlow.value = result
  } catch (e) {
    if (requestId === flowRequestId) flowError.value = e.message
  } finally {
    if (requestId === flowRequestId) flowLoading.value = false
  }
}

onMounted(async () => {
  await Promise.all([
    refreshAll().catch((e) => { error.value = e.message }),
    load(),
    loadMonthlyFlow(),
  ])
})
watch(accountScope, load)
watch([flowMonth, flowScope], loadMonthlyFlow)

const flowScale = computed(() => Math.max(1, monthlyFlow.value?.deposit.total || 0, monthlyFlow.value?.withdrawal.total || 0))

function openEntry() {
  if (!people.value.length) sheet.value = 'person'
  else sheet.value = 'entry'
}

async function saved(res) {
  sheet.value = null
  toast(`ثبت شد — مانده ${res.person.name}: ${fmt(res.balance)} تومان`)
  await Promise.all([refreshAll(), load()])
}

async function personCreated(person) {
  sheet.value = null
  toast(`${person.contact_type === 'organization' ? 'سازمان' : 'شخص'} «${person.name}» اضافه شد`)
  await refreshAll()
  router.push(`/people/${person.id}`)
}

async function planCreated(plan) {
  sheet.value = null
  toast('قسط ثبت شد')
  await load()
  router.push(`/plans/${plan.id}`)
}

function openPlan() {
  sheet.value = 'plan'
}

function scrollToPeople() {
  document.getElementById('home-people')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

function issuerProfileSaved() {
  issuerProfileOpen.value = false
  toast('اطلاعات صادرکنندهٔ فاکتور ذخیره شد')
}
</script>

<template>
  <header class="home-heading">
    <div>
      <p class="page-title">سلام {{ store.me?.user?.name || 'دوست من' }}</p>
      <h1>نمای کلی حساب‌ها</h1>
      <p class="muted">طلب‌ها، بدهی‌ها، اقساط و حساب‌های مشترکت را یک‌جا ببین.</p>
    </div>
    <button class="home-action" aria-label="ثبت تراکنش" @click="openEntry"><Icon name="plus" /></button>
  </header>

  <router-link v-if="store.me?.pending" to="/approvals" class="banner" style="text-decoration: none; color: inherit">
    <span class="dot" />
    {{ fmt(store.me.pending) }} اعلام پرداخت منتظر تأیید توست
    <span class="go"><Icon name="back" style="width: 18px; height: 18px; transform: scaleX(-1)" /></span>
  </router-link>

  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-if="loading && !plans" class="list" aria-busy="true">
    <div v-for="i in 4" :key="i" class="skeleton" />
  </div>

  <template v-else>
    <section class="overview-grid" aria-label="خلاصه مالی">
      <button class="overview-card" @click="scrollToPeople">
        <span class="overview-title"><Icon name="people" /> دفتر من</span>
        <span class="overview-pair">
          <span><small>طلب</small><b class="t-credit">{{ compact(summaries.personal.receivable || 0) }}</b></span>
          <span><small>بدهی</small><b class="t-debt">{{ compact(summaries.personal.payable || 0) }}</b></span>
        </span>
        <span class="overview-foot">{{ num(people.length) }} شخص و سازمان</span>
      </button>

      <button class="overview-card" @click="router.push('/plans')">
        <span class="overview-title"><Icon name="calendar" /> اقساط</span>
        <span class="overview-pair">
          <span><small>دریافت</small><b class="t-credit">{{ compact(summaries.installment.receive.remaining) }}</b></span>
          <span><small>پرداخت</small><b class="t-debt">{{ compact(summaries.installment.pay.remaining) }}</b></span>
        </span>
        <span class="overview-foot">
          {{ num(summaries.installment.receive.remaining_n + summaries.installment.pay.remaining_n) }} قسط باقی‌مانده
        </span>
      </button>

      <button class="overview-card" @click="router.push('/shared')">
        <span class="overview-title"><Icon name="shared" /> نزد دیگران</span>
        <span class="overview-pair">
          <span><small>طلب من</small><b class="t-credit">{{ compact(summaries.shared.receive) }}</b></span>
          <span><small>بدهی من</small><b class="t-debt">{{ compact(summaries.shared.pay) }}</b></span>
        </span>
        <span class="overview-foot">{{ num(accounts?.length || 0) }} حساب مشترک</span>
      </button>
    </section>
    <div class="home-shortcuts">
      <button class="btn btn-ghost" @click="openPlan"><Icon name="calendar" />ثبت قسط یا وام</button>
      <button class="btn btn-ghost" @click="openEntry"><Icon name="plus" />ثبت تراکنش</button>
      <button class="btn btn-ghost" @click="issuerProfileOpen = true"><Icon name="people" />مشخصات صادرکنندهٔ فاکتور</button>
    </div>

    <section class="home-section flow-section" aria-labelledby="monthly-flow-title" :aria-busy="flowLoading">
      <div class="section-heading">
        <h2 id="monthly-flow-title">گردش مالی ماهانه</h2>
        <label class="flow-month">
          <select v-model="flowMonth" class="field" aria-label="انتخاب ماه گزارش">
            <option v-for="m in monthlyFlow?.months || []" :key="m.value" :value="m.value">{{ m.label }}</option>
            <option v-if="!monthlyFlow" :value="flowMonth">{{ flowMonth }}</option>
          </select>
        </label>
      </div>
      <div class="balance-filters flow-scopes" role="group" aria-label="دفتر گزارش">
        <button type="button" class="balance-filter" :class="{ active: flowScope === 'personal' }" :aria-pressed="flowScope === 'personal'" @click="flowScope = 'personal'">دفتر شخصی</button>
        <button type="button" class="balance-filter" :class="{ active: flowScope === 'family' }" :aria-pressed="flowScope === 'family'" @click="flowScope = 'family'">دفتر خانوادگی</button>
      </div>
      <p v-if="flowError" class="err" style="margin: 8px 18px" role="alert">{{ flowError }}</p>
      <div v-else-if="flowLoading && !monthlyFlow" class="list" aria-busy="true"><div class="skeleton" /></div>
      <template v-else-if="monthlyFlow">
        <p v-if="flowLoading" class="flow-updating">در حال به‌روزرسانی…</p>
        <div class="flow-card">
          <div class="flow-net" :class="monthlyFlow.net >= 0 ? 't-credit' : 't-debt'">
            <small>خالص {{ monthlyFlow.month_label }}</small>
            <b>{{ monthlyFlow.net < 0 ? '−' : '+' }}{{ compact(monthlyFlow.net) }} <small>تومان</small></b>
            <span>{{ num(monthlyFlow.transaction_count) }} تراکنش در {{ num(monthlyFlow.days_elapsed) }} روز</span>
          </div>
          <div class="flow-comparison" aria-label="مقایسه واریز و برداشت">
            <i class="flow-deposit" :style="{ flexGrow: monthlyFlow.deposit.total / flowScale }" />
            <i class="flow-withdrawal" :style="{ flexGrow: monthlyFlow.withdrawal.total / flowScale }" />
          </div>
          <div class="flow-columns">
            <article class="flow-side deposit">
              <span class="flow-label"><i />واریزها</span>
              <b class="flow-total">{{ compact(monthlyFlow.deposit.total) }} <small>تومان</small></b>
              <span>{{ num(monthlyFlow.deposit.count) }} تراکنش · میانگین {{ compact(monthlyFlow.deposit.average_per_transaction) }} تومان</span>
              <span>میانگین روزانه {{ compact(monthlyFlow.deposit.daily_average) }} تومان</span>
            </article>
            <article class="flow-side withdrawal">
              <span class="flow-label"><i />برداشت‌ها</span>
              <b class="flow-total">{{ compact(monthlyFlow.withdrawal.total) }} <small>تومان</small></b>
              <span>{{ num(monthlyFlow.withdrawal.count) }} تراکنش · میانگین {{ compact(monthlyFlow.withdrawal.average_per_transaction) }} تومان</span>
              <span>میانگین روزانه {{ compact(monthlyFlow.withdrawal.daily_average) }} تومان</span>
            </article>
          </div>
        </div>
      </template>
    </section>

    <section v-if="people.length" class="home-section">
      <div class="section-heading">
        <h2>بیشترین مانده‌ها</h2>
        <button class="text-link" @click="scrollToPeople">دفتر حساب‌ها</button>
      </div>
      <div class="balance-filters" role="group" aria-label="نوع مانده">
        <button type="button" class="balance-filter receive" :class="{ active: balanceSide === 'receive' }"
          :aria-pressed="balanceSide === 'receive'" @click="balanceSide = 'receive'">طلب‌های من</button>
        <button type="button" class="balance-filter pay" :class="{ active: balanceSide === 'pay' }"
          :aria-pressed="balanceSide === 'pay'" @click="balanceSide = 'pay'">بدهی‌های من</button>
      </div>
      <div v-if="priorityBalances.length" class="list">
        <button v-for="person in priorityBalances" :key="person.id" class="row"
          @click="router.push(`/people/${person.id}`)">
          <span class="avatar" :class="tone(person.balance)">{{ initial(person.name) }}</span>
          <span class="who">
            <span class="name" style="display: block">{{ person.name }}</span>
            <span class="sub">{{ person.contact_type === 'organization' ? 'سازمان' : 'شخص' }}</span>
          </span>
          <span class="amt">
            <span class="n" :class="balanceSide === 'receive' ? 't-credit' : 't-debt'">{{ compact(person.balance) }}</span>
            <span class="w">تومان</span>
          </span>
        </button>
      </div>
      <p v-else class="balance-empty">
        {{ balanceSide === 'receive' ? 'حسابی با ماندهٔ طلب وجود ندارد.' : 'حسابی با ماندهٔ بدهی وجود ندارد.' }}
      </p>
    </section>

    <section v-if="upcomingItems.length" class="home-section">
      <div class="section-heading">
        <h2>سررسیدهای نزدیک</h2>
        <button class="text-link" @click="router.push('/plans')">همه اقساط</button>
      </div>
      <div class="list">
        <button v-for="item in upcomingItems" :key="`${item.friend ? 's' : 'm'}-${item.id}`"
          class="row upcoming-row"
          @click="router.push(item.friend ? `/shared-plans/${item.plan_id}` : `/plans/${item.plan_id}`)">
          <span class="due-badge" :class="{ late: item.days < 0, today: item.days === 0 }">
            {{ dayText(item.days) }}<small>{{ item.label }}</small>
          </span>
          <span class="who">
            <span class="name" style="display: block">{{ item.title }}</span>
            <span class="sub">{{ item.contact_name || (item.friend ? item.owner : 'وام شخصی') }} · {{ item.side === 'receive' ? 'دریافت' : 'پرداخت' }}</span>
          </span>
          <span class="amt">
            <span class="n" :class="item.side === 'receive' ? 't-credit' : 't-debt'">{{ compact(item.amount) }}</span>
            <span class="w">تومان</span>
          </span>
        </button>
      </div>
    </section>

    <section v-if="accounts?.length" class="home-section">
      <div class="section-heading">
        <h2>حساب‌های به‌اشتراک‌گذاشته‌شده با من</h2>
        <button class="text-link" @click="router.push('/shared')">مشاهده همه</button>
      </div>
      <div class="list">
        <button v-for="account in accounts.slice(0, 4)" :key="account.id" class="row" @click="router.push(`/shared/${account.id}`)">
          <span class="avatar" :class="friendTone(account.balance)">{{ initial(account.name) }}</span>
          <span class="who">
            <span class="name" style="display: block">{{ account.name }}</span>
            <span class="sub">{{ account.contact_type === 'organization' ? 'سازمان' : `حساب ${account.owner.name}` }}</span>
          </span>
          <span class="amt">
            <span class="n" :class="'t-' + friendTone(account.balance)">{{ account.balance ? compact(account.balance) : '—' }}</span>
            <span class="w">{{ friendWord(account.balance) }}</span>
          </span>
        </button>
      </div>
    </section>

    <section id="home-people" class="home-section">
      <div class="section-heading">
        <h2>افراد و سازمان‌ها</h2>
        <button class="text-link" @click="sheet = 'person'">افزودن</button>
      </div>
      <div class="balance-filters" role="tablist" aria-label="حوزه حساب‌ها">
        <button type="button" class="balance-filter" :class="{ active: accountScope === 'personal' }" :aria-selected="accountScope === 'personal'" @click="accountScope = 'personal'">حساب‌های من</button>
        <button type="button" class="balance-filter" :class="{ active: accountScope === 'family' }" :aria-selected="accountScope === 'family'" @click="accountScope = 'family'">حساب‌های خانوادگی</button>
      </div>
      <div v-if="people.length > 6" class="search">
        <input v-model="q" type="search" placeholder="جستجوی اسم" aria-label="جستجوی اسم" />
      </div>
      <div v-if="!people.length" class="empty">
        <strong>دفتر شخصی‌ات هنوز خالی است</strong>
        اگر کسی حسابی را با تو به‌اشتراک گذاشته، آن را بالاتر می‌بینی؛ برای دفتر خودت شخص یا سازمان اضافه کن.
        <div><button class="btn btn-ghost" @click="sheet = 'person'"><Icon name="plus" />افزودن شخص یا سازمان</button></div>
      </div>
      <div v-else class="list">
        <button v-for="person in filteredPeople" :key="person.id" class="row" @click="router.push(`/people/${person.id}`)">
          <span class="avatar" :class="tone(person.balance)">{{ initial(person.name) }}</span>
          <span class="who">
            <span class="name" style="display: block">{{ person.name }}</span>
            <span class="sub">
              <template v-if="person.contact_type === 'organization'">سازمان · {{ fmt(person.member_count) }} عضو</template>
              <template v-else>{{ person.linked ? 'متصل' : '' }}{{ person.tx_count ? ` · ${fmt(person.tx_count)} تراکنش` : person.linked ? '' : 'بدون تراکنش' }}</template>
            </span>
          </span>
          <span class="amt">
            <span class="n" :class="'t-' + tone(person.balance)">{{ person.balance ? compact(person.balance) : '—' }}</span>
            <span class="w">{{ ownerWord(person.balance) }}</span>
          </span>
        </button>
        <p v-if="!filteredPeople.length" class="empty" style="padding: 20px">نتیجه‌ای پیدا نشد.</p>
      </div>
    </section>

    <section v-if="transactions.length" class="home-section">
      <div class="section-heading">
        <h2>آخرین تراکنش‌ها</h2>
        <button class="text-link" @click="router.push('/feed')">همه تراکنش‌ها</button>
      </div>
      <div class="list">
        <button v-for="tx in transactions.slice(0, 3)" :key="tx.id" class="row" @click="router.push(`/people/${tx.contact_id}`)">
          <span class="tx-sign" :class="tx.delta > 0 ? 't-credit' : 't-debt'">{{ tx.delta > 0 ? '+' : '−' }}</span>
          <span class="who">
            <span class="name" style="display: block">{{ tx.contact_name }}</span>
            <span class="sub">{{ tx.reason || tx.day }}</span>
          </span>
          <span class="amt"><span class="n" :class="tx.delta > 0 ? 't-credit' : 't-debt'">{{ compact(tx.amount) }}</span><span class="w">تومان</span></span>
        </button>
      </div>
    </section>
  </template>

  <button class="fab" @click="openEntry"><Icon name="plus" />ثبت</button>

  <EntrySheet v-if="sheet === 'entry'" :people="people" @close="sheet = null" @saved="saved" />
  <NameSheet v-if="sheet === 'person'" @close="sheet = null" @saved="personCreated" />
  <PlanSheet v-if="sheet === 'plan'" :people="people" @close="sheet = null" @saved="planCreated" />
  <IssuerProfileSheet v-if="issuerProfileOpen" @close="issuerProfileOpen = false" @saved="issuerProfileSaved" />
</template>

<style scoped>
.home-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 8px 18px 14px;
}
.home-heading .page-title {
  padding: 0;
}
.home-heading h1 {
  margin-top: 2px;
  font-size: 23px;
}
.home-heading .muted {
  margin-top: 3px;
  font-size: 12px;
}
.home-action {
  display: grid;
  width: 44px;
  height: 44px;
  flex: none;
  place-items: center;
  border-radius: 14px;
  background: var(--accent);
  color: var(--accent-ink);
}
.home-action svg {
  width: 22px;
  height: 22px;
}
.overview-grid {
  display: grid;
  gap: 10px;
  padding: 0 18px;
}
.home-shortcuts {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 9px;
  padding: 10px 18px 0;
}
.home-shortcuts .btn {
  min-width: 0;
  padding-inline: 8px;
  font-size: 13px;
}
.home-shortcuts .btn:last-child {
  grid-column: 1 / -1;
}
.overview-card {
  display: grid;
  gap: 7px;
  width: 100%;
  padding: 13px 14px 10px;
  border: 1px solid var(--line);
  border-radius: 15px;
  background: var(--surface);
  text-align: right;
}
.overview-card:active {
  background: color-mix(in srgb, var(--line) 45%, var(--surface));
}
.overview-title {
  display: flex;
  align-items: center;
  gap: 7px;
  font-weight: 700;
}
.overview-title svg {
  width: 17px;
  height: 17px;
  color: var(--muted);
}
.overview-pair {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}
.overview-pair > span {
  display: grid;
  gap: 1px;
}
.overview-pair small,
.overview-foot {
  color: var(--muted);
  font-size: 12px;
}
.overview-pair b {
  font-size: 19px;
  line-height: 1.35;
}
.overview-foot {
  border-top: 1px solid var(--line);
  padding-top: 5px;
}
.home-section {
  margin-top: 18px;
}
.section-heading {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 10px;
  padding: 0 18px 8px;
}
.section-heading h2 {
  font-size: 15px;
}
.text-link {
  color: var(--credit);
  font-size: 12px;
  font-weight: 700;
}
.upcoming-row {
  gap: 9px;
}
.due-badge {
  display: grid;
  min-width: 62px;
  padding: 4px 6px;
  border-radius: 9px;
  background: var(--credit-soft);
  color: var(--credit);
  text-align: center;
  font-size: 11px;
  font-weight: 700;
}
.due-badge small {
  font-size: 9px;
  font-weight: 400;
}
.due-badge.today {
  background: var(--accent);
  color: var(--accent-ink);
}
.due-badge.late {
  background: var(--debt-soft);
  color: var(--debt);
}
.tx-sign {
  width: 22px;
  flex: none;
  font-size: 18px;
  font-weight: 800;
  text-align: center;
}
.home-section .empty {
  margin-top: 0;
}
.flow-month {
  width: min(52%, 190px);
}
.flow-month .field {
  margin: 0;
  min-height: 38px;
  padding: 6px 10px;
  font-size: 13px;
}
.flow-scopes {
  padding-bottom: 12px;
}
.flow-section .balance-filter.active {
  border-color: var(--focus);
  color: var(--ink);
}
.flow-card {
  margin: 0 18px;
  padding: 16px;
  border: 1px solid var(--line);
  border-radius: 16px;
  background: var(--surface);
}
.flow-net {
  display: grid;
  justify-items: center;
  gap: 4px;
}
.flow-net > small,
.flow-net > span,
.flow-side > span:not(.flow-label) {
  color: var(--muted);
  font-size: 11px;
}
.flow-net > b {
  font-size: 25px;
  line-height: 1.4;
}
.flow-net > b small,
.flow-total small {
  font-size: 11px;
  font-weight: 500;
}
.flow-comparison {
  display: flex;
  gap: 4px;
  height: 7px;
  margin: 14px 0;
  overflow: hidden;
  border-radius: 8px;
  background: var(--line);
}
.flow-comparison i {
  min-width: 0;
  border-radius: inherit;
}
.flow-deposit {
  background: var(--credit);
}
.flow-withdrawal {
  background: var(--debt);
}
.flow-columns {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}
.flow-side {
  display: grid;
  align-content: start;
  gap: 5px;
  min-width: 0;
}
.flow-label {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 700;
}
.flow-label i {
  width: 8px;
  height: 8px;
  border-radius: 50%;
}
.flow-side.deposit .flow-label i {
  background: var(--credit);
}
.flow-side.withdrawal .flow-label i {
  background: var(--debt);
}
.flow-total {
  font-size: 17px;
  line-height: 1.5;
}
.flow-updating {
  margin: -4px 18px 8px;
  color: var(--muted);
  font-size: 11px;
  text-align: left;
}
.balance-filters {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
  padding: 0 18px 8px;
}
.balance-filter {
  min-height: 36px;
  border: 1px solid var(--line);
  border-radius: 11px;
  background: var(--surface);
  color: var(--muted);
  font-size: 13px;
  font-weight: 700;
}
.balance-filter.active.receive {
  border-color: var(--credit);
  background: var(--credit-soft);
  color: var(--credit);
}
.balance-filter.active {
  border-color: var(--accent);
  background: var(--surface);
  color: var(--accent);
}
.balance-filter.active.pay {
  border-color: var(--debt);
  background: var(--debt-soft);
  color: var(--debt);
}
.balance-empty {
  padding: 10px 18px;
  color: var(--muted);
  font-size: 13px;
}
@media (min-width: 430px) {
  .overview-grid {
    grid-template-columns: 1fr 1fr;
  }
  .overview-card:first-child {
    grid-column: span 2;
  }
}
</style>
