<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api'
import { compact, friendTone, friendWord, initial } from '../format'

const router = useRouter()
const accounts = ref(null)
const error = ref('')

onMounted(async () => {
  try {
    accounts.value = (await api.get('/shared')).accounts
  } catch (e) {
    error.value = e.message
  }
})
</script>

<template>
  <p class="page-title">حساب من نزد دیگران</p>
  <p v-if="error" class="err" style="margin: 16px 18px" role="alert">{{ error }}</p>
  <div v-else-if="accounts === null" class="list" aria-busy="true"><div v-for="i in 2" :key="i" class="skeleton" /></div>
  <div v-else-if="!accounts.length" class="empty">
    <strong>هنوز حسابی اینجا نیست</strong>
    وقتی کسی لینک دعوت حساب مشترک را برایت بفرستد و قبول کنی، مانده و تراکنش‌هایتان اینجا دیده می‌شود.
  </div>
  <div v-else class="list">
    <button v-for="a in accounts" :key="a.id" class="row" @click="router.push(`/shared/${a.id}`)">
      <span class="avatar" :class="friendTone(a.balance)">{{ initial(a.name) }}</span>
      <span class="who">
        <span class="name" style="display: block">{{ a.name }}</span>
        <span v-if="a.contact_type === 'organization'" class="sub">سازمان · اشتراک چندنفره</span>
      </span>
      <span class="amt">
        <span class="n" :class="'t-' + friendTone(a.balance)" style="display: block">{{ a.balance ? compact(a.balance) : '—' }}</span>
        <span class="w">{{ friendWord(a.balance) }}</span>
      </span>
    </button>
  </div>
</template>
