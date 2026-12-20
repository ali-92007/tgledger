<script setup>
import { ref, onMounted, nextTick } from 'vue'
import Sheet from './Sheet.vue'
import LogoField from './LogoField.vue'
import { api } from '../api'
import { haptic } from '../tg'

const props = defineProps({ person: { type: Object, default: null } })
const emit = defineEmits(['close', 'saved'])

const name = ref(props.person?.name ?? '')
const contactType = ref(props.person?.contact_type ?? 'person')
const accountScope = ref(props.person?.account_scope ?? 'personal')
const phone = ref(props.person?.phone ?? '')
const address = ref(props.person?.address ?? '')
const logoData = ref(props.person?.logo_data ?? '')
const busy = ref(false)
const error = ref('')
const el = ref(null)

async function submit() {
  error.value = ''
  if (!name.value.trim()) return (error.value = 'اسم را بنویس.')
  busy.value = true
  try {
    const res = props.person
      ? await api.post(`/people/${props.person.id}/update`, {
          name: name.value,
          account_scope: accountScope.value,
          ...(contactType.value === 'organization' ? { phone: phone.value, address: address.value, logo_data: logoData.value } : {}),
        })
      : await api.post('/people', {
          name: name.value,
          contact_type: contactType.value,
          account_scope: accountScope.value,
          ...(contactType.value === 'organization' ? { phone: phone.value, address: address.value, logo_data: logoData.value } : {}),
        })
    haptic.ok()
    emit('saved', res.person)
  } catch (e) {
    haptic.err()
    error.value = e.message
  } finally {
    busy.value = false
  }
}
onMounted(() => nextTick(() => el.value?.focus()))
</script>

<template>
  <Sheet :title="person ? (contactType === 'organization' ? 'اطلاعات سازمان' : 'تغییر نام') : 'شخص جدید'" @close="emit('close')">
    <form @submit.prevent="submit">
      <label class="label" for="nm">اسم</label>
      <input id="nm" ref="el" v-model="name" class="field" maxlength="40" autocomplete="off" placeholder="مثلاً علی رضایی" />
      <label class="label">حوزه حساب</label>
      <div class="seg" role="group" aria-label="حوزه حساب">
        <button type="button" :class="{ on: accountScope === 'personal' }" @click="accountScope = 'personal'">حساب من</button>
        <button type="button" :class="{ on: accountScope === 'family' }" @click="accountScope = 'family'">حساب خانوادگی</button>
      </div>
      <p class="muted" style="margin-top: 8px; font-size: 13px">
        حساب‌های خانوادگی مثل حساب پدر جدا از گزارش مالی خودت باقی می‌مانند؛ با همین حساب می‌توانی پرداخت‌ها را تایید کنی.
      </p>
      <template v-if="!person">
        <label class="label">نوع</label>
        <div class="seg" role="group" aria-label="نوع مخاطب">
          <button type="button" :class="{ on: contactType === 'person' }" @click="contactType = 'person'">شخص</button>
          <button type="button" :class="{ on: contactType === 'organization' }" @click="contactType = 'organization'">سازمان</button>
        </div>
        <p v-if="contactType === 'organization'" class="muted" style="margin-top: 8px; font-size: 13px">
          می‌توانی برای هر عضو لینک دعوت جداگانه بسازی؛ اعضا فقط حساب را می‌بینند و پرداخت را برای تایید اعلام می‌کنند.
        </p>
      </template>
      <template v-if="contactType === 'organization'">
        <label class="label" for="org-phone">شماره تماس <span class="muted">(اختیاری)</span></label>
        <input id="org-phone" v-model="phone" class="field" maxlength="50" inputmode="tel" autocomplete="tel" />
        <label class="label" for="org-address">نشانی <span class="muted">(اختیاری)</span></label>
        <textarea id="org-address" v-model="address" class="field" maxlength="1000" rows="3" autocomplete="street-address" />
        <LogoField id="org-logo" v-model="logoData" />
      </template>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <button class="btn btn-accent full" :disabled="busy">{{ person ? 'ذخیره' : contactType === 'organization' ? 'افزودن سازمان' : 'افزودن شخص' }}</button>
    </form>
  </Sheet>
</template>
