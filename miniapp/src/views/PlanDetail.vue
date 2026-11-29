<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import TopBar from '../components/TopBar.vue'
import Icon from '../components/Icon.vue'
import Sheet from '../components/Sheet.vue'
import { api } from '../api'
import { refreshAll, toast } from '../store'
import { fmt, num, kindIcon } from '../format'
import { confirmDialog } from '../tg'

/** Owner view (/plans/:id) and linked-friend view (/shared-plans/:id) share this page. */
const props = defineProps({ friend: Boolean })
const route = useRoute()
const router = useRouter()
const id = computed(() => Number(route.params.id))
const base = computed(() => (props.friend ? '/shared-plans' : '/plans'))

const plan = ref(null)
const error = ref('')
const busy = ref(0)
const menu = ref(false)

async function load() {
  try {
    plan.value = (await api.get(`${base.value}/${id.value}`)).plan
    error.value = ''
  } catch (e) {
    error.value = e.message
  }
}
onMounted(load)

const dayText = (d) => (d === 0 ? 'امروز' : d === 1 ? 'فردا' : d > 0 ? `${num(d)} روز دیگر` : `${num(-d)} روز گذشته`)
const pct = computed(() => (plan.value ? Math.round((plan.value.paid / Math.max(1, plan.value.total)) * 100) : 0))
const receive = computed(() => plan.value?.side === 'receive')

async function act(part, what) {
  busy.value = part.id
  try {
    const res = await api.post(`/installments/${part.id}/${what}`)
    plan.value = res.plan
    toast(
      { paid: 'ثبت شد', claim: 'برای تایید ارسال شد', reject: 'رد شد', undo: 'برگشت خورد' }[what],
    )
    refreshAll()
  } catch (e) {
    toast(e.message, 'err')
  } finally {
    busy.value = 0
  }
}

async function undo(part) {
  if (await confirmDialog('این قسط دوباره «پرداخت‌نشده» شود؟ ردیف حسابش هم لغو می‌شود.')) act(part, 'undo')
}

async function cancelPlan() {
  menu.value = false
  if (!(await confirmDialog('این مورد حذف شود؟ ردیف حسابش هم لغو می‌شود.'))) return
  try {
    await api.post(`/plans/${id.value}/cancel`)
    await refreshAll()
    toast('حذف شد')
    router.replace('/plans')
  } catch (e) {
    toast(e.message, 'err')
  }
}

const label = (p) => {
  if (p.status === 'paid') return receive.value ? 'دریافت شد' : 'پرداخت شد'
  if (p.status === 'claimed') return 'منتظر تایید'
  return dayText(p.days)
}
</script>

<template>
  <TopBar :title="plan?.title || ''" back="/plans">
    <button v-if="plan && !friend" class="icon-btn" aria-label="گزینه‌ها" @click="menu = true"><Icon name="more" /></button>
  </TopBar>

  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="!plan" class="list" aria-busy="true"><div v-for="i in 3" :key="i" class="skeleton" /></div>

  <template v-else>
    <section class="hero">
      <div class="who">{{ kindIcon[plan.kind] }} {{ plan.kind_label }}{{ plan.contact_name ? ' · ' + plan.contact_name : '' }}{{ friend ? ' · ' + plan.owner : '' }}</div>
      <div class="big" :class="receive ? 't-credit' : 't-debt'">
        {{ plan.closed ? 'تسویه' : fmt(plan.remaining) }}<small v-if="!plan.closed">تومان {{ receive ? 'طلب مانده' : 'بدهی مانده' }}</small>
      </div>
      <p class="sentence">{{ num(plan.paid_n) }} از {{ num(plan.n_parts) }} قسط · جمع {{ fmt(plan.total) }} تومان<template v-if="plan.ref_no"> · چک {{ plan.ref_no }}</template></p>
      <div class="bar big-bar"><i :style="{ width: pct + '%' }" :class="receive ? 'cr' : 'db'" /></div>
    </section>

    <h3 class="sec">اقساط</h3>
    <div class="list">
      <div v-for="p in plan.parts" :key="p.id" class="part" :class="[p.status, { late: p.status !== 'paid' && p.days < 0 }]">
        <span class="part-n">{{ num(p.seq) }}</span>
        <span class="part-mid">
          <b>{{ p.label }}</b>
          <small>{{ p.status === 'paid' ? (p.paid_day ? label(p) + ' · ' + p.paid_day : label(p)) : label(p) }}</small>
        </span>
        <span class="part-amt" :class="receive ? 't-credit' : 't-debt'">{{ fmt(p.amount) }}</span>
        <span class="part-act">
          <button v-if="p.can_pay && p.status !== 'claimed'" class="mini ok" :disabled="busy === p.id" @click="act(p, 'paid')">{{ receive ? 'دریافت شد' : 'پرداخت کردم' }}</button>
          <template v-if="p.status === 'claimed' && !friend">
            <button class="mini ok" :disabled="busy === p.id" @click="act(p, 'paid')">تایید</button>
            <button class="mini" :disabled="busy === p.id" @click="act(p, 'reject')">رد</button>
          </template>
          <button v-if="p.can_claim" class="mini ok" :disabled="busy === p.id" @click="act(p, 'claim')">پرداخت کردم</button>
          <button v-if="p.can_undo" class="mini" :disabled="busy === p.id" @click="undo(p)">برگشت</button>
        </span>
      </div>
    </div>

    <p v-if="plan.note" class="muted" style="margin: 12px 18px">{{ plan.note }}</p>
    <p class="muted" style="margin: 12px 18px">
      <template v-if="friend">هر وقت قسط را پرداخت کردی «پرداخت کردم» را بزن؛ بعد از تایید {{ plan.owner }} ثبت می‌شود. یادآوری‌ها در ربات برایت می‌آید.</template>
      <template v-else>یادآوری: {{ plan.remind_before ? `از ${num(plan.remind_before)} روز قبل` : 'روز سررسید' }}در ربات{{ plan.linked && plan.shared ? ' (برای طرف مقابل هم)' : '' }}.{{ plan.in_ledger ? ' با هر قسط، مانده‌ی حساب این شخص هم به‌روز می‌شود.' : '' }}</template>
    </p>
  </template>

  <Sheet v-if="menu" :title="plan?.title" @close="menu = false">
    <button class="menu-item danger" @click="cancelPlan"><Icon name="trash" />حذف این مورد</button>
  </Sheet>
</template>
