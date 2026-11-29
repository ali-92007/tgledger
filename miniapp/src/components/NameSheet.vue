<script setup>
import { ref, onMounted, nextTick } from 'vue'
import Sheet from './Sheet.vue'
import { api } from '../api'
import { haptic } from '../tg'

const props = defineProps({ person: { type: Object, default: null } })
const emit = defineEmits(['close', 'saved'])

const name = ref(props.person?.name ?? '')
const contactType = ref(props.person?.contact_type ?? 'person')
const busy = ref(false)
const error = ref('')
const el = ref(null)

async function submit() {
  error.value = ''
  if (!name.value.trim()) return (error.value = 'اسم را بنویس.')
  busy.value = true
  try {
    const res = props.person
      ? await api.post(`/people/${props.person.id}/update`, { name: name.value })
      : await api.post('/people', { name: name.value, contact_type: contactType.value })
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
  <Sheet :title="person ? 'تغییر نام' : 'شخص جدید'" @close="emit('close')">
    <form @submit.prevent="submit">
      <label class="label" for="nm">اسم</label>
      <input id="nm" ref="el" v-model="name" class="field" maxlength="40" autocomplete="off" placeholder="مثلاً علی رضایی" />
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
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <button class="btn btn-accent full" :disabled="busy">{{ person ? 'ذخیره' : contactType === 'organization' ? 'افزودن سازمان' : 'افزودن شخص' }}</button>
    </form>
  </Sheet>
</template>
