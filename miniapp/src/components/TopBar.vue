<script setup>
import { useRouter } from 'vue-router'
import Icon from './Icon.vue'

const props = defineProps({ title: String, back: { type: String, default: '/' } })
const router = useRouter()
const goBack = () => (window.history.length > 1 ? router.back() : router.replace(props.back))
</script>

<template>
  <header class="topbar">
    <button class="icon-btn" aria-label="بازگشت" @click="goBack"><Icon name="back" /></button>
    <strong class="grow" style="font-size: 17px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ title }}</strong>
    <slot />
  </header>
</template>
