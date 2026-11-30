<script setup>
import { computed, ref } from 'vue'
import Sheet from './Sheet.vue'
import { api } from '../api'
import { fmt, parseNumber } from '../format'
import { haptic } from '../tg'

const props = defineProps({ person: { type: Object, required: true } })
const emit = defineEmits(['close', 'saved'])

let nextId = 1
const items = ref([newItem()])
const invoiceNote = ref('')
const busy = ref(false)
const error = ref('')

function newItem() {
  return { id: nextId++, description: '', quantity: '1', unitPrice: '', discountPercent: '0' }
}

function number(value) {
  const parsed = parseNumber(String(value ?? ''))
  return Number.isInteger(parsed) ? parsed : 0
}

const totals = computed(() => {
  return items.value.reduce(
    (result, item) => {
      const lineSubtotal = number(item.quantity) * number(item.unitPrice)
      const discountPercent = number(item.discountPercent)
      const discount = Math.round((lineSubtotal * discountPercent) / 100)
      result.subtotal += lineSubtotal
      result.discount += discount
      result.total += lineSubtotal - discount
      return result
    },
    { subtotal: 0, discount: 0, total: 0 },
  )
})

function addItem() {
  items.value.push(newItem())
}

function removeItem(id) {
  if (items.value.length > 1) items.value = items.value.filter((item) => item.id !== id)
}

async function submit() {
  error.value = ''
  if (items.value.some((item) => {
    const quantity = parseNumber(item.quantity)
    const unitPrice = parseNumber(item.unitPrice)
    const discountPercent = parseNumber(item.discountPercent)
    return !item.description.trim()
      || !Number.isInteger(quantity) || quantity < 1 || quantity > 100000
      || !Number.isInteger(unitPrice) || unitPrice < 1
      || !Number.isInteger(discountPercent) || discountPercent < 0 || discountPercent > 99
  })) {
    error.value = 'شرح و تعداد (۱ تا ۱۰۰٬۰۰۰)، قیمت واحد و تخفیف صحیح (۰ تا ۹۹٪) را برای همهٔ اقلام وارد کن.'
    return
  }
  if (totals.value.total < 1) {
    error.value = 'مبلغ نهایی فاکتور باید بیشتر از صفر باشد.'
    return
  }
  busy.value = true
  try {
    const result = await api.post(`/people/${props.person.id}/invoices`, {
      items: items.value.map((item) => ({
        description: item.description.trim(),
        quantity: number(item.quantity),
        unit_price: number(item.unitPrice),
        discount_percent: number(item.discountPercent),
      })),
      invoice_note: invoiceNote.value.trim(),
    })
    haptic.ok()
    emit('saved', result)
  } catch (e) {
    haptic.err()
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Sheet title="فاکتور جدید سازمان" @close="emit('close')">
    <form @submit.prevent="submit">
      <p class="muted" style="margin: 0 0 12px">
        خریدار: {{ person.name }} · مشخصات فروشنده از «مشخصات صادرکنندهٔ فاکتور» در صفحهٔ خانه می‌آید.
        مبلغ نهایی به‌عنوان بدهی ثبت و PDF برای تو و اعضا ارسال می‌شود.
      </p>
      <section v-for="(item, index) in items" :key="item.id" class="invoice-item">
        <header class="invoice-item-head">
          <b>قلم {{ fmt(index + 1) }}</b>
          <button v-if="items.length > 1" class="mini" type="button" @click="removeItem(item.id)">حذف</button>
        </header>
        <label class="label" :for="`invoice-description-${item.id}`">شرح کالا / خدمات</label>
        <input :id="`invoice-description-${item.id}`" v-model="item.description" class="field" maxlength="200" placeholder="مثلاً طراحی سایت" />
        <div class="invoice-item-grid">
          <div>
            <label class="label" :for="`invoice-quantity-${item.id}`">تعداد</label>
            <input :id="`invoice-quantity-${item.id}`" v-model="item.quantity" class="field" inputmode="numeric" />
          </div>
          <div>
            <label class="label" :for="`invoice-price-${item.id}`">قیمت واحد (تومان)</label>
            <input :id="`invoice-price-${item.id}`" v-model="item.unitPrice" class="field" inputmode="numeric" placeholder="۰" />
          </div>
          <div>
            <label class="label" :for="`invoice-discount-${item.id}`">تخفیف ٪</label>
            <input :id="`invoice-discount-${item.id}`" v-model="item.discountPercent" class="field" inputmode="numeric" />
          </div>
        </div>
      </section>
      <button class="btn btn-ghost full" type="button" @click="addItem">افزودن قلم دیگر</button>

      <section class="invoice-totals">
        <div><span>جمع اقلام</span><b>{{ fmt(totals.subtotal) }} تومان</b></div>
        <div><span>تخفیف</span><b>{{ fmt(totals.discount) }} تومان</b></div>
        <div class="invoice-grand"><span>مبلغ نهایی</span><b>{{ fmt(totals.total) }} تومان</b></div>
      </section>

      <label class="label" for="invoice-note">توضیحات فاکتور <span class="muted">(اختیاری؛ در صورت خالی بودن پیش‌فرض سازمان می‌آید)</span></label>
      <textarea id="invoice-note" v-model="invoiceNote" class="field" maxlength="1000" rows="3" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <button class="btn btn-accent full" :disabled="busy">{{ busy ? 'در حال ثبت و ارسال PDF…' : 'ثبت فاکتور و ارسال PDF' }}</button>
    </form>
  </Sheet>
</template>

<style scoped>
.invoice-item {
  border: 1px solid var(--line, #e2e6eb);
  border-radius: 12px;
  padding: 12px;
  margin: 12px 0;
}
.invoice-item-head,
.invoice-totals > div {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.invoice-item-grid {
  display: grid;
  grid-template-columns: 0.7fr 1.3fr 0.7fr;
  gap: 8px;
}
.invoice-totals {
  margin: 14px 0;
  padding: 10px 12px;
  background: var(--surface-2, #f5f7fa);
  border-radius: 12px;
}
.invoice-totals > div {
  padding: 6px 0;
}
.invoice-grand {
  border-top: 1px solid var(--line, #e2e6eb);
  font-weight: 700;
}
</style>
