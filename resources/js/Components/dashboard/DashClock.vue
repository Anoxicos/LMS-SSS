<script setup>
import { computed } from 'vue'
import { useDashboard } from '@/composables/useDashboard'

// The time figure that leads every queue row, so a queue reads like a departures board.
const props = defineProps({
  days: { type: Number, required: true },
  mode: { type: String, default: 'due', validator: value => ['due', 'waiting'].includes(value) },
})

const { count, t } = useDashboard()

const tone = computed(() => {
  if (props.mode === 'waiting') return props.days >= 7 ? 'late' : props.days >= 3 ? 'soon' : 'calm'

  return props.days < 0 ? 'late' : props.days <= 14 ? 'soon' : 'calm'
})

const figure = computed(() => (props.days === 0 ? t('dash-clock-today') : count('dash-days', Math.abs(props.days))))

const caption = computed(() => {
  if (props.mode === 'waiting') return t(props.days === 0 ? 'dash-clock-submitted' : 'dash-clock-waiting')
  if (props.days === 0) return t('dash-clock-last-day')

  return props.days < 0 ? t('dash-clock-overdue') : count('dash-clock-left', props.days)
})
</script>

<template>
  <span class="dash-clock" :class="`is-${tone}`">
    <strong>{{ figure }}</strong>
    <small>{{ caption }}</small>
  </span>
</template>
