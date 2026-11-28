<script setup>
import { onMounted, ref } from 'vue'
import TopBar from '../components/TopBar.vue'
import { api } from '../api'
import { store, refreshAll, toast } from '../store'
import { fmt, ownerWord } from '../format'

const claims = ref(null)
const busy = ref(0)
const error = ref('')

async function load() {
  try {
    claims.value = (await api.get('/claims')).claims
  } catch (e) {
    error.value = e.message
  }
}
onMounted(load)

async function resolve(c, action) {
  busy.value = c.id
  try {
    const res = await api.post(`/claims/${c.id}/${action}`)
    toast(action === 'approve' ? `ثبت شد — مانده ${c.contact_name}: ${fmt(res.balance)} تومان` : 'رد شد')
    await Promise.all([load(), refreshAll()])
  } catch (e) {
    toast(e.message, 'err')
    load()
  } finally {
    busy.value = 0
  }
}
</script>

<template>
  <TopBar title="تاییدیه‌ها" />
  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="claims === null" class="list" aria-busy="true"><div v-for="i in 2" :key="i" class="skeleton" /></div>
  <div v-else-if="!claims.length" class="empty">
    <strong>همه چیز بررسی شده</strong>
    وقتی دوستی اعلام پرداخت کند، اینجا برای تایید یا رد می‌آید.
  </div>
  <div v-else class="list">
    <article v-for="c in claims" :key="c.id" class="claim">
      <div class="top">
        <strong>{{ c.claimant }}</strong>
        <span class="muted" style="font-size: 12.5px">{{ c.day }} · {{ c.time }}</span>
      </div>
      <div class="amount">{{ fmt(c.amount) }} <small style="font-size: 13px; font-weight: 600">تومان</small></div>
      <div class="muted">حساب «{{ c.contact_name }}» · {{ c.reason || 'بدون علت' }}</div>
      <div class="muted" style="font-size: 12.5px">مانده فعلی: {{ c.balance ? `${fmt(c.balance)} ${ownerWord(c.balance)}` : 'تسویه' }}</div>
      <div class="btns">
        <button class="btn btn-accent grow" :disabled="busy === c.id" @click="resolve(c, 'approve')">تایید و ثبت</button>
        <button class="btn btn-ghost grow" :disabled="busy === c.id" @click="resolve(c, 'reject')">رد</button>
      </div>
    </article>
  </div>
</template>
