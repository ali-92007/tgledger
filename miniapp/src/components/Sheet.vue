<script setup>
import { onMounted, onBeforeUnmount } from 'vue'

const emit = defineEmits(['close'])
defineProps({ title: String })

const onKey = (e) => e.key === 'Escape' && emit('close')
onMounted(() => {
  document.addEventListener('keydown', onKey)
  document.body.style.overflow = 'hidden'
})
onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKey)
  document.body.style.overflow = ''
})
</script>

<template>
  <Teleport to="body">
    <div class="backdrop" @click.self="emit('close')">
      <div class="sheet" role="dialog" aria-modal="true" :aria-label="title">
        <div class="grip" />
        <h2 v-if="title">{{ title }}</h2>
        <slot />
      </div>
    </div>
  </Teleport>
</template>
