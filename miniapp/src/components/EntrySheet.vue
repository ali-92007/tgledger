<script setup>
import { computed, ref, nextTick, onMounted, watch } from 'vue'
import Sheet from './Sheet.vue'
import { api } from '../api'
import { fmt, parseNumber } from '../format'
import { haptic } from '../tg'

/**
 * mode "owner": record add/sub in my ledger · mode "claim": friend announces "I paid".
 * person: fixed person (from the person page) or null → pick one.
 */
const props = defineProps({
  mode: { type: String, default: 'owner' },
  person: { type: Object, default: null },
  people: { type: Array, default: () => [] },
  type: { type: String, default: 'add' },
})
const emit = defineEmits(['close', 'saved'])

const kind = ref(props.type)
const personId = ref(props.person?.id ?? props.people[0]?.id ?? null)
const amountText = ref('')
const unit = ref(1e6)
const reason = ref('')
const invoiceNote = ref('')
const busy = ref(false)
const error = ref('')
const amountEl = ref(null)

const units = [
  { v: 1, label: 'تومان' },
  { v: 1e3, label: 'هزار' },
  { v: 1e6, label: 'میلیون' },
]
const presets = [
  { n: 100, u: 1e3, t: '۱۰۰ هزار' },
  { n: 500, u: 1e3, t: '۵۰۰ هزار' },
  { n: 1, u: 1e6, t: '۱ میلیون' },
  { n: 5, u: 1e6, t: '۵ میلیون' },
  { n: 10, u: 1e6, t: '۱۰ میلیون' },
]

const amount = computed(() => {
  const n = parseNumber(amountText.value)
  return Number.isFinite(n) ? Math.round(n * unit.value) : 0
})
const selectedPerson = computed(() => props.person || props.people.find((p) => p.id === personId.value) || null)
const isOrganization = computed(() => props.mode === 'owner' && selectedPerson.value?.contact_type === 'organization')
watch(personId, () => {
  invoiceNote.value = ''
})

const title = computed(() => {
  if (props.mode === 'claim') return 'اعلام پرداخت'
  return kind.value === 'add' ? 'افزودن به حساب' : 'کسر از حساب'
})
const cta = computed(() => (props.mode === 'claim' ? 'ارسال برای تایید' : 'ثبت'))

function preset(p) {
  amountText.value = String(p.n)
  unit.value = p.u
  haptic.tap()
}

async function submit() {
  error.value = ''
  if (!personId.value) return (error.value = 'اول یک شخص انتخاب کن.')
  if (amount.value <= 0) return (error.value = 'مبلغ را وارد کن.')
  busy.value = true
  try {
    const body = {
      contact_id: personId.value,
      amount: amount.value,
      reason: reason.value.trim(),
      ...(isOrganization.value ? { invoice_note: invoiceNote.value.trim() } : {}),
    }
    const res =
      props.mode === 'claim'
        ? await api.post('/claims', body)
        : await api.post('/transactions', { ...body, type: kind.value })
    haptic.ok()
    emit('saved', res)
  } catch (e) {
    haptic.err()
    error.value = e.message
  } finally {
    busy.value = false
  }
}

onMounted(() => nextTick(() => amountEl.value?.focus()))
</script>

<template>
  <Sheet :title="title" @close="emit('close')">
    <form @submit.prevent="submit">
      <div v-if="mode === 'owner'" class="seg" role="group" aria-label="نوع تراکنش">
        <button type="button" class="add" :class="{ on: kind === 'add' }" @click="kind = 'add'">افزودن (باید بدهد)</button>
        <button type="button" class="sub" :class="{ on: kind === 'sub' }" @click="kind = 'sub'">کسر (پرداخت شد)</button>
      </div>

      <template v-if="!person">
        <label class="label" for="who">برای چه کسی</label>
        <select id="who" v-model="personId" class="field">
          <option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </template>

      <label class="label" for="amt">مبلغ</label>
      <div class="amount-row">
        <input id="amt" ref="amountEl" v-model="amountText" class="field" inputmode="decimal" autocomplete="off" placeholder="۰" />
        <div class="seg small" role="group" aria-label="واحد">
          <button v-for="u in units" :key="u.v" type="button" :class="{ on: unit === u.v }" @click="unit = u.v">{{ u.label }}</button>
        </div>
      </div>
      <div class="chips">
        <button v-for="p in presets" :key="p.t" type="button" class="chip" @click="preset(p)">{{ p.t }}</button>
      </div>
      <p class="preview" :class="amount > 0 ? (mode === 'claim' || kind === 'sub' ? 't-debt' : 't-credit') : 'muted'">
        {{ amount > 0 ? `${fmt(amount)} تومان` : '' }}
      </p>

      <label class="label" for="why">علت <span class="muted">(اختیاری)</span></label>
      <input id="why" v-model="reason" class="field" maxlength="300" autocomplete="off" placeholder="مثلاً بابت ناهار" />

      <template v-if="isOrganization">
        <label class="label" for="invoice-note">توضیحات این فاکتور <span class="muted">(اختیاری؛ خالی بماند از پیش‌فرض سازمان استفاده می‌شود)</span></label>
        <textarea id="invoice-note" v-model="invoiceNote" class="field" maxlength="1000" rows="3" />
      </template>

      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <button class="btn btn-accent full" :disabled="busy">{{ busy ? 'در حال ارسال…' : cta }}</button>
    </form>
  </Sheet>
</template>
