<script setup>
import { computed, ref, watch } from 'vue'
import Sheet from './Sheet.vue'
import { api } from '../api'
import { fmt, num, parseNumber, jalaliTodayText, toLatin } from '../format'
import { haptic } from '../tg'

/** Create a loan / cheque / debt with its installments. */
const props = defineProps({
  people: { type: Array, default: () => [] },
  personId: { type: Number, default: null },
  plan: { type: Object, default: null },
})
const emit = defineEmits(['close', 'saved'])

const kinds = [
  { v: 'loan', t: 'وام' },
  { v: 'cheque', t: 'چک' },
  { v: 'debt', t: 'قرض' },
]
const kind = ref(props.plan?.kind || 'loan')
const direction = ref(props.plan?.direction || 'lent')
const contactId = ref(props.plan?.contact_id || props.personId || 0)
const accountScope = ref(props.personId
  ? (props.people.find((p) => p.id === Number(props.personId))?.account_scope || 'personal')
  : (props.plan?.account_scope || 'personal'))
const title = ref(props.plan?.title || '')
const amountMode = ref('each') // each | total
const amountText = ref('')
const unit = ref(1e6)
const count = ref(props.plan?.n_parts || 12)
const firstDue = ref(props.plan?.first_due || jalaliTodayText())
const remind = ref(props.plan?.remind_before ?? 1)
const shared = ref(props.plan?.shared ?? true)
const inLedger = ref(props.plan?.in_ledger ?? true)
const refNo = ref(props.plan?.ref_no || '')
const note = ref(props.plan?.note || '')
const busy = ref(false)
const error = ref('')

const units = [
  { v: 1, label: 'تومان' },
  { v: 1e3, label: 'هزار' },
  { v: 1e6, label: 'میلیون' },
]
const person = computed(() => props.people.find((p) => p.id === Number(contactId.value)) || null)
watch(person, (p) => {
  if (p?.account_scope) accountScope.value = p.account_scope
})
const isCheque = computed(() => kind.value === 'cheque')
const isEdit = computed(() => !!props.plan)
const n = computed(() => (isCheque.value ? 1 : Math.max(1, Math.min(120, Number(count.value) || 1))))
const amount = computed(() => {
  const v = parseNumber(amountText.value)
  return Number.isFinite(v) ? Math.round(v * unit.value) : 0
})
const total = computed(() => (amountMode.value === 'each' || isCheque.value ? amount.value * n.value : amount.value))
const each = computed(() => (amountMode.value === 'each' || isCheque.value ? amount.value : Math.floor(amount.value / n.value)))

function setKind(k) {
  kind.value = k
  if (k === 'cheque') count.value = 1
  else if (count.value === 1) count.value = 12
}

async function submit() {
  error.value = ''
  if (isEdit.value) {
    busy.value = true
    try {
      const body = {
        kind: kind.value,
        direction: direction.value,
        title: title.value.trim(),
        contact_id: Number(contactId.value) || 0,
        shared: shared.value,
        in_ledger: inLedger.value,
        remind_before: Number(remind.value),
        account_scope: accountScope.value,
        ref_no: refNo.value.trim(),
        note: note.value.trim(),
        first_due: toLatin(firstDue.value).trim(),
      }
      const res = await api.post(`/plans/${props.plan.id}/update`, body)
      haptic.ok()
      emit('saved', res.plan)
    } catch (e) {
      haptic.err()
      error.value = e.message
    } finally {
      busy.value = false
    }
    return
  }
  if (amount.value <= 0) return (error.value = 'مبلغ را وارد کن.')
  busy.value = true
  try {
    const body = {
      kind: kind.value,
      direction: direction.value,
      title: title.value.trim(),
      contact_id: Number(contactId.value) || 0,
      first_due: toLatin(firstDue.value).trim(),
      count: n.value,
      shared: shared.value,
      in_ledger: inLedger.value,
      remind_before: Number(remind.value),
      account_scope: accountScope.value,
      ref_no: refNo.value.trim(),
    }
    if (amountMode.value === 'each' || isCheque.value) body.amount = amount.value
    else body.total = amount.value
    const res = await api.post('/plans', body)
    haptic.ok()
    emit('saved', res.plan)
  } catch (e) {
    haptic.err()
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Sheet :title="isEdit ? 'ویرایش وام / چک / قرض' : 'قسط / وام / چک جدید'" @close="emit('close')">
    <form @submit.prevent="submit">
      <label class="label">حوزه حساب</label>
      <div class="seg" role="group" aria-label="حوزه حساب وام یا چک">
        <button type="button" :class="{ on: accountScope === 'personal' }" @click="accountScope = 'personal'">حساب من</button>
        <button type="button" :class="{ on: accountScope === 'family' }" @click="accountScope = 'family'">حساب خانوادگی</button>
      </div>
      <p class="muted" style="margin-top: 6px; font-size: 13px">
        {{ isEdit && person ? 'با تغییر حوزه، حساب طرف‌حساب و وام‌های مرتبطش هم به همان بخش منتقل می‌شوند.' : 'وام‌ها و چک‌های خانوادگی مثل حساب پدر در بخش جداگانه و خارج از گزارش‌های مالی خودت می‌مانند.' }}
      </p>

      <div class="seg" role="group" aria-label="نوع">
        <button v-for="k in kinds" :key="k.v" type="button" :class="{ on: kind === k.v }" @click="setKind(k.v)">{{ k.t }}</button>
      </div>

      <div class="seg" role="group" aria-label="جهت" style="margin-top: 10px">
        <button type="button" class="add" :class="{ on: direction === 'lent' }" @click="direction = 'lent'">طلب من (باید به من بدهد)</button>
        <button type="button" class="sub" :class="{ on: direction === 'borrowed' }" @click="direction = 'borrowed'">بدهی من (باید بپردازم)</button>
      </div>

      <label class="label" for="pl-who">طرف حساب <span class="muted">(اختیاری)</span></label>
      <select id="pl-who" v-model="contactId" class="field">
        <option :value="0">بدون شخص — فقط برای خودم</option>
        <option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}{{ p.linked ? ' (متصل)' : '' }}</option>
      </select>

      <label class="label" for="pl-title">عنوان <span class="muted">(اختیاری)</span></label>
      <input id="pl-title" v-model="title" class="field" maxlength="80" autocomplete="off" :placeholder="isCheque ? 'مثلاً چک اجاره' : 'مثلاً وام ماشین'" />

      <template v-if="!isCheque && !isEdit">
        <div class="seg small" role="group" aria-label="نوع مبلغ" style="margin-top: 12px">
          <button type="button" :class="{ on: amountMode === 'each' }" @click="amountMode = 'each'">مبلغ هر قسط</button>
          <button type="button" :class="{ on: amountMode === 'total' }" @click="amountMode = 'total'">مبلغ کل</button>
        </div>
      </template>
      <template v-if="isEdit">
        <div class="preview">
          <span>مبلغ کل: <b>{{ fmt(props.plan.total) }} تومان</b></span>
          <span>{{ isCheque ? 'یک چک' : `${num(count)} قسط × ${fmt(props.plan.next_installment_amount || Math.floor(props.plan.total / count))} تومان` }}</span>
          <small>مبلغ و تعداد اقساط قابل ویرایش نیستند.</small>
        </div>
        <label class="label" for="pl-d">اولین سررسید</label>
        <input id="pl-d" v-model="firstDue" class="field ltr" inputmode="numeric" autocomplete="off" placeholder="1405/09/15" />
      </template>
      <template v-else>
        <label class="label" for="pl-amt">{{ isCheque ? 'مبلغ چک' : amountMode === 'each' ? 'مبلغ هر قسط' : 'مبلغ کل' }}</label>
        <div class="amount-row">
          <input id="pl-amt" v-model="amountText" class="field" inputmode="decimal" autocomplete="off" placeholder="۰" />
          <div class="seg small" role="group" aria-label="واحد">
            <button v-for="u in units" :key="u.v" type="button" :class="{ on: unit === u.v }" @click="unit = u.v">{{ u.label }}</button>
          </div>
        </div>
      </template>

      <div v-if="!isCheque && !isEdit" class="two-col">
        <div>
          <label class="label" for="pl-n">تعداد قسط</label>
          <input id="pl-n" v-model="count" class="field" inputmode="numeric" autocomplete="off" />
        </div>
        <div>
          <label class="label" for="pl-d">اولین سررسید</label>
          <input id="pl-d" v-model="firstDue" class="field ltr" inputmode="numeric" autocomplete="off" placeholder="1405/09/15" />
        </div>
      </div>
      <template v-else>
        <template v-if="!isEdit">
          <label class="label" for="pl-d">تاریخ سررسید چک</label>
          <input id="pl-d" v-model="firstDue" class="field ltr" inputmode="numeric" autocomplete="off" placeholder="1405/09/15" />
        </template>
      </template>
      <template v-if="isCheque">
        <label class="label" for="pl-ref">شماره چک <span class="muted">(اختیاری)</span></label>
        <input id="pl-ref" v-model="refNo" class="field" maxlength="100" autocomplete="off" />
      </template>

      <p v-if="!isEdit" class="preview" :class="total > 0 ? 't-credit' : 'muted'">
        <template v-if="total > 0">{{ isCheque ? '' : `${num(n)} قسط × ${fmt(each)} = ` }}{{ fmt(total) }} تومان</template>
      </p>

      <label class="label" for="pl-rm">یادآوری</label>
      <select id="pl-rm" v-model="remind" class="field">
        <option :value="0">فقط روز سررسید</option>
        <option :value="1">از ۱ روز قبل</option>
        <option :value="2">از ۲ روز قبل</option>
        <option :value="3">از ۳ روز قبل</option>
        <option :value="7">از ۷ روز قبل</option>
      </select>

      <label class="label" for="pl-note">توضیح <span class="muted">(اختیاری)</span></label>
      <textarea id="pl-note" v-model="note" class="field" maxlength="300" rows="3" />

      <template v-if="person">
        <label class="check"><input v-model="inLedger" type="checkbox" /> در حساب {{ person.name }} هم ثبت شود (مانده با هر قسط به‌روز می‌شود)</label>
        <label v-if="person.linked" class="check"><input v-model="shared" type="checkbox" /> {{ person.linked_name || person.name }} ببیند و یادآوری بگیرد</label>
        <p v-else class="muted" style="margin-top: 6px">برای اینکه خودش یادآوری بگیرد و «پرداخت کردم» بزند، اول از صفحه‌ی او لینک دعوت بفرست.</p>
      </template>

      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <button class="btn btn-accent full" :disabled="busy">{{ busy ? 'در حال ثبت…' : 'ثبت' }}</button>
    </form>
  </Sheet>
</template>
