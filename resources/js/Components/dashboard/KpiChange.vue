<script setup>
import { computed } from 'vue'
import { useDashboard } from '@/composables/useDashboard'
import { useKpiFormat } from './KpiFormat'

const props = defineProps({
  value: { type: [Number, String], default: null },
  previous: { type: [Number, String], default: null },
  // points: rates. days: durations. count: plain quantities, which also get a relative change.
  unit: { type: String, default: 'count' },
  // Direction that counts as an improvement: 'up', 'down', or empty when neither is.
  better: { type: String, default: '' },
  previousLabel: { type: String, default: '' },
  emptyLabel: { type: String, required: true },
})

const { t } = useDashboard()
const { hasValue, formatRate, difference, pluralize } = useKpiFormat()

// A count of zero has no relative change. A measured rate or duration of zero is a real baseline.
const comparable = computed(() =>
  hasValue(props.previous) && (props.unit !== 'count' || Number(props.previous) > 0))

const change = computed(() => {
  if (!comparable.value || !hasValue(props.value)) return null

  const amount = difference(props.value, props.previous)
  if (!amount) return { tone: '', text: t('dash-kpi-change-none') }

  const direction = amount > 0 ? 'up' : 'down'
  const relative = props.unit === 'count'
    ? { percent: formatRate(Math.abs(amount) / Number(props.previous) * 100) }
    : {}
  const text = pluralize(`dash-kpi-change-${props.unit}-${direction}`, amount, relative)

  if (!props.better) return { tone: '', text: t('dash-kpi-change-neutral', { change: text }) }

  return props.better === direction
    ? { tone: 'is-success', text: t('dash-kpi-change-better', { change: text }) }
    : { tone: 'is-danger', text: t('dash-kpi-change-worse', { change: text }) }
})
</script>

<template>
  <div class="kpi-change">
    <span v-if="change" :class="change.tone ? ['dash-status', change.tone] : 'kpi-change__plain'">{{ change.text }}</span>
    <span>{{ comparable ? t('dash-kpi-previous', { value: previousLabel }) : emptyLabel }}</span>
  </div>
</template>

<style scoped lang="scss">
.kpi-change { display: flex; flex-direction: column; gap: 2px; font-size: 0.8125rem; }
.kpi-change__plain { color: var(--dash-ink); font-weight: 500; }
.dash-status { align-items: baseline; white-space: normal; }
</style>
