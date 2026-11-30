<script setup>
import { onMounted, ref } from 'vue'
import Sheet from './Sheet.vue'
import LogoField from './LogoField.vue'
import { api } from '../api'
import { haptic } from '../tg'

const emit = defineEmits(['close', 'saved'])
const profile = ref({ company_name: '', phone: '', address: '', logo_data: '' })
const loading = ref(true)
const busy = ref(false)
const error = ref('')

onMounted(async () => {
  try {
    const result = await api.get('/issuer-profile')
    profile.value = { ...profile.value, ...result.profile, logo_data: result.profile.logo_data || '' }
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})

async function submit() {
  error.value = ''
  busy.value = true
  try {
    const result = await api.post('/issuer-profile', profile.value)
    haptic.ok()
    emit('saved', result.profile)
  } catch (e) {
    haptic.err()
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Sheet title="اطلاعات صادرکننده" @close="emit('close')">
    <p class="muted" style="margin: 0 0 12px">
      این مشخصات به‌عنوان فروشنده روی فاکتورهای سازمانی می‌آید؛ اطلاعات خریدار را در پروندهٔ همان سازمان وارد کن.
    </p>
    <div v-if="loading" class="empty" aria-busy="true">در حال بارگذاری…</div>
    <form v-else @submit.prevent="submit">
      <label class="label" for="issuer-name">نام شرکت / صادرکننده</label>
      <input id="issuer-name" v-model="profile.company_name" class="field" maxlength="100" placeholder="مثلاً پیشگامان" required />
      <label class="label" for="issuer-phone">شماره تماس <span class="muted">(اختیاری)</span></label>
      <input id="issuer-phone" v-model="profile.phone" class="field" maxlength="50" inputmode="tel" autocomplete="tel" />
      <label class="label" for="issuer-address">نشانی <span class="muted">(اختیاری)</span></label>
      <textarea id="issuer-address" v-model="profile.address" class="field" maxlength="1000" rows="3" autocomplete="street-address" />
      <LogoField id="issuer-logo" v-model="profile.logo_data" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <button class="btn btn-accent full" :disabled="busy">{{ busy ? 'در حال ذخیره…' : 'ذخیره اطلاعات صادرکننده' }}</button>
    </form>
  </Sheet>
</template>
