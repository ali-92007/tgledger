<script setup>
import { ref } from 'vue'

defineProps({
  modelValue: { type: String, default: '' },
  id: { type: String, required: true },
  label: { type: String, default: 'لوگوی سازمان' },
})
const emit = defineEmits(['update:modelValue'])
const error = ref('')
const input = ref(null)

function choose(event) {
  error.value = ''
  const file = event.target.files?.[0]
  if (!file) return
  if (!['image/png', 'image/jpeg'].includes(file.type)) {
    error.value = 'فقط تصویر PNG یا JPEG قابل استفاده است.'
    event.target.value = ''
    return
  }
  if (file.size > 512 * 1024) {
    error.value = 'حجم لوگو نباید بیشتر از ۵۱۲ کیلوبایت باشد.'
    event.target.value = ''
    return
  }
  const reader = new FileReader()
  reader.onload = () => {
    if (typeof reader.result === 'string') emit('update:modelValue', reader.result)
  }
  reader.onerror = () => {
    error.value = 'خواندن فایل لوگو ناموفق بود.'
  }
  reader.readAsDataURL(file)
}

function clear() {
  emit('update:modelValue', '')
  if (input.value) input.value.value = ''
}
</script>

<template>
  <div class="logo-field">
    <label class="label" :for="id">{{ label }} <span class="muted">(اختیاری)</span></label>
    <div class="logo-preview">
      <img v-if="modelValue" :src="modelValue" alt="پیش‌نمایش لوگو" />
      <span v-else class="muted">لوگویی انتخاب نشده</span>
      <button v-if="modelValue" type="button" class="mini" @click="clear">حذف لوگو</button>
    </div>
    <input :id="id" ref="input" class="field" type="file" accept="image/png,image/jpeg" @change="choose" />
    <p class="muted logo-help">PNG یا JPEG · حداکثر ۵۱۲ کیلوبایت</p>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
  </div>
</template>

<style scoped>
.logo-preview {
  display: flex;
  min-height: 58px;
  align-items: center;
  gap: 10px;
  margin-bottom: 8px;
}
.logo-preview img {
  width: 58px;
  height: 58px;
  object-fit: contain;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: var(--surface);
}
.logo-help {
  margin-top: 5px;
  font-size: 11px;
}
</style>
