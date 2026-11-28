<script setup>
import { ref, onMounted, nextTick } from 'vue'
import Sheet from './Sheet.vue'
import { api } from '../api'
import { haptic } from '../tg'

const props = defineProps({ person: { type: Object, default: null } })
const emit = defineEmits(['close', 'saved'])

const name = ref(props.person?.name ?? '')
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
      : await api.post('/people', { name: name.value })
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
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <button class="btn btn-accent full" :disabled="busy">{{ person ? 'ذخیره' : 'افزودن' }}</button>
    </form>
  </Sheet>
</template>
