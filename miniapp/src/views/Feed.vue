<script setup>
import { onMounted, ref } from 'vue'
import Ledger from '../components/Ledger.vue'
import { api } from '../api'

const rows = ref([])
const page = ref(1)
const pages = ref(1)
const total = ref(0)
const loading = ref(true)
const error = ref('')

async function load(p = 1) {
  try {
    const res = await api.get('/transactions', { page: p })
    rows.value = p === 1 ? res.rows : [...rows.value, ...res.rows]
    page.value = res.page
    pages.value = res.pages
    total.value = res.total
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}
onMounted(() => load())
</script>

<template>
  <p class="page-title">همه تراکنش‌ها</p>
  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="loading" class="list" aria-busy="true"><div v-for="i in 5" :key="i" class="skeleton" /></div>
  <div v-else-if="!rows.length" class="empty">
    <strong>هنوز تراکنشی ثبت نشده</strong>
    بعد از اولین ثبت، همه ردیف‌ها از همه افراد اینجا به ترتیب زمان می‌آیند.
  </div>
  <template v-else>
    <Ledger :rows="rows" show-name can-void />
    <button v-if="page < pages" class="more-link" @click="load(page + 1)">نمایش قدیمی‌تر</button>
  </template>
</template>
