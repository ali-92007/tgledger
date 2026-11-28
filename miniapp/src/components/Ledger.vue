<script setup>
import { computed, ref } from 'vue'
import { fmt, num, compact, tone, friendTone } from '../format'
import { confirmDialog } from '../tg'

/**
 * The ledger table: day groups, columns شرح / مبلغ / مانده.
 * friend=true flips wording/colours to the friend's point of view and hides the void action.
 */
const props = defineProps({
  rows: { type: Array, required: true },
  friend: Boolean,
  showName: Boolean,
  canVoid: Boolean,
})
const emit = defineEmits(['void'])

const open = ref(null)

const groups = computed(() => {
  const out = []
  for (const r of props.rows) {
    const last = out[out.length - 1]
    if (last && last.day === r.day) last.rows.push(r)
    else out.push({ day: r.day, rows: [r] })
  }
  return out
})

const amountTone = (r) => (props.friend ? friendTone(r.delta) : tone(r.delta))
const runningTone = (r) => (props.friend ? friendTone(r.running) : tone(r.running))
const sign = (r) => (r.delta > 0 ? '+' : '\u2212')

async function askVoid(r) {
  if (await confirmDialog(`تراکنش ${fmt(r.amount)} تومانی لغو شود؟`)) emit('void', r)
}
</script>

<template>
  <div :class="{ two: showName }">
    <div class="ledger-head" aria-hidden="true">
      <span>شرح</span><span>مبلغ</span><span v-if="!showName">مانده</span>
    </div>
    <template v-for="g in groups" :key="g.day">
      <div class="day">{{ g.day }}</div>
      <template v-for="r in g.rows" :key="r.id">
        <button class="entry" type="button" @click="open = open === r.id ? null : r.id" :aria-expanded="open === r.id">
          <span class="c-what">
            <span class="reason">{{ r.reason || (showName ? r.contact_name : 'بدون علت') }}</span>
            <span class="meta">
              <template v-if="showName && r.reason">{{ r.contact_name }} · </template>{{ r.time }}<template v-if="r.source === 'claim'"> · تاییدشده</template>
            </span>
          </span>
          <span class="c-amt" :class="'t-' + amountTone(r)"><bdi dir="rtl">{{ sign(r) }}{{ compact(r.amount) }}</bdi></span>
          <span v-if="!showName" class="c-run" :class="'t-' + runningTone(r)">
            <template v-if="r.running !== null">{{ compact(r.running) }}</template>
          </span>
        </button>
        <div v-if="open === r.id" class="entry-detail">
          <span>{{ fmt(r.amount) }} تومان · {{ r.date }} · شماره {{ num(r.id) }}</span>
          <button v-if="canVoid && !friend" class="btn btn-danger" @click="askVoid(r)">لغو تراکنش</button>
        </div>
      </template>
    </template>
  </div>
</template>
