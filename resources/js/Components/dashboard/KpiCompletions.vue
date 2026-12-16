<script setup>
import { computed } from 'vue'
import DashEmpty from './DashEmpty.vue'
import DashPanel from './DashPanel.vue'
import KpiMonthTable from './KpiMonthTable.vue'
import { useDashboard } from '@/composables/useDashboard'
import { currentLanguage, useKpiFormat } from './KpiFormat'

const props = defineProps({ months: { type: Array, default: () => [] } })

const { t, formatMonth, formatNumber } = useDashboard()
const { formatFullMonth, axisLabels } = useKpiFormat()

// Apex needs literal colors. Completions keep the hue they have on the dashboard chart.
const COLOR = '#ff5a36'

const rows = computed(() => props.months.map(month => ({
  key: month.key,
  label: formatMonth(month.key),
  month: month.partial ? t('dash-kpi-partial', { month: formatFullMonth(month.key) }) : formatFullMonth(month.key),
  value: Number(month.completions) || 0,
  completions: formatNumber(month.completions),
})))

const peak = computed(() => Math.max(0, ...rows.value.map(row => row.value)))
const note = computed(() => (peak.value && props.months.some(month => month.partial) ? t('dash-kpi-partial-hint') : ''))

// Steps of 1, 2 or 5 times a power of ten, never below 1, so small counts do not get fractional ticks.
const axis = computed(() => {
  const target = Math.max(1, peak.value / 4)
  const magnitude = 10 ** Math.floor(Math.log10(target))
  const step = [1, 2, 5, 10].map(factor => factor * magnitude).find(value => value >= target)
  const ticks = Math.max(1, Math.ceil(peak.value / step))

  return { max: step * ticks, ticks }
})

// Fixed widths stay slim on wide screens. Two years of columns only fit a phone as a share of the slot.
const columnWidth = computed(() => {
  if (rows.value.length <= 7) return '24px'

  return rows.value.length <= 13 ? '14px' : '55%'
})

// Apex caches formatted labels, so a new language or set of months remounts the chart.
const chartKey = computed(() => `${currentLanguage()}-${rows.value.map(row => row.key).join()}`)

const series = computed(() => [{ name: t('dash-sa-completions'), data: rows.value.map(row => row.value) }])

const options = computed(() => ({
  chart: {
    type: 'bar',
    fontFamily: 'inherit',
    toolbar: { show: false },
    zoom: { enabled: false },
    animations: { enabled: false },
    parentHeightOffset: 0,
  },
  colors: [COLOR],
  plotOptions: { bar: { columnWidth: columnWidth.value, borderRadius: 4, borderRadiusApplication: 'end' } },
  fill: { opacity: 1 },
  states: { active: { filter: { type: 'none' } } },
  dataLabels: { enabled: false },
  legend: { show: false },
  grid: { strokeDashArray: 0, padding: { top: 0, right: 0, bottom: 0, left: 8 } },
  xaxis: {
    categories: axisLabels(rows.value.map(row => row.label)),
    axisBorder: { show: false },
    axisTicks: { show: false },
    labels: { rotate: 0, style: { fontSize: '12px' } },
  },
  yaxis: {
    min: 0,
    max: axis.value.max,
    tickAmount: axis.value.ticks,
    labels: { formatter: value => formatNumber(value), style: { fontSize: '12px' } },
  },
  tooltip: {
    shared: true,
    intersect: false,
    x: { formatter: (value, { dataPointIndex } = {}) => rows.value[dataPointIndex]?.month ?? '' },
    y: { formatter: value => formatNumber(value) },
  },
}))

const columns = computed(() => [{ key: 'completions', label: t('dash-sa-completions') }])
</script>

<template>
  <DashPanel :title="t('dash-kpi-completions-by-month')" :note="note" flush>
    <DashEmpty v-if="!peak" :title="t('dash-kpi-completions-empty-title')" :text="t('dash-kpi-completions-empty-text')" />
    <template v-else>
      <div class="kpi-completions" role="img" :aria-label="t('dash-kpi-completions-alt')">
        <apexchart :key="chartKey" class="apex-charts" type="bar" height="240" :options="options" :series="series" />
      </div>
      <KpiMonthTable :columns="columns" :rows="rows" :label="t('dash-kpi-completions-by-month')" />
    </template>
  </DashPanel>
</template>

<style scoped lang="scss">
.kpi-completions { min-height: 264px; padding: 16px 20px 8px; }

.kpi-completions :deep(.apexcharts-canvas) {
  .apexcharts-text { fill: var(--dash-text); }
  .apexcharts-gridline { stroke: var(--dash-line); }
  .apexcharts-tooltip { color: var(--dash-ink); font-size: 0.8125rem; }
}

@media (max-width: 575.98px) {
  .kpi-completions { padding: 12px 14px 4px; }
}
</style>
