<script setup>
import { computed } from 'vue'
import i18n from '@/i18n'
import DashEmpty from './DashEmpty.vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({ months: { type: Array, default: () => [] } })

const { t, formatMonth, formatNumber } = useDashboard()

// Apex needs literal colors. This pair passes color blindness and contrast checks on both panel surfaces.
const COLORS = ['#1f5cff', '#ff5a36']

// Apex caches formatted labels, so a language change remounts the chart.
const language = computed(() => i18n.global.locale?.value ?? i18n.global.locale)

const rows = computed(() => props.months.map(month => ({
  key: month.key,
  label: formatMonth(month.key),
  enrollments: Number(month.enrollments) || 0,
  completions: Number(month.completions) || 0,
})))

const peak = computed(() => Math.max(0, ...rows.value.flatMap(row => [row.enrollments, row.completions])))

// Steps of 1, 2 or 5 times a power of ten, never below 1, so small counts do not get fractional ticks.
const axis = computed(() => {
  const target = Math.max(1, peak.value / 4)
  const magnitude = 10 ** Math.floor(Math.log10(target))
  const step = [1, 2, 5, 10].map(factor => factor * magnitude).find(value => value >= target)
  const ticks = Math.max(1, Math.ceil(peak.value / step))

  return { max: step * ticks, ticks }
})

const legend = computed(() => [t('ui-enrollments'), t('dash-sa-completions')])

const series = computed(() => [
  { name: legend.value[0], data: rows.value.map(row => row.enrollments) },
  { name: legend.value[1], data: rows.value.map(row => row.completions) },
])

const options = computed(() => ({
  chart: {
    type: 'bar',
    fontFamily: 'inherit',
    toolbar: { show: false },
    zoom: { enabled: false },
    animations: { enabled: false },
    parentHeightOffset: 0,
  },
  colors: COLORS,
  plotOptions: { bar: { columnWidth: '22px', borderRadius: 4, borderRadiusApplication: 'end' } },
  // Apex trims each column by the stroke width, which leaves the 2px gap between neighbors.
  stroke: { show: true, width: 2, colors: ['transparent'] },
  fill: { opacity: 1 },
  states: { active: { filter: { type: 'none' } } },
  dataLabels: { enabled: false },
  legend: { show: false },
  grid: { strokeDashArray: 0, padding: { top: 0, right: 0, bottom: 0, left: 8 } },
  xaxis: {
    // Month and year on two lines, so six labels fit on a phone.
    categories: rows.value.map(row => row.label.split(' ')),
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
  tooltip: { shared: true, intersect: false, y: { formatter: value => formatNumber(value) } },
  responsive: [{ breakpoint: 576, options: { plotOptions: { bar: { columnWidth: '14px' } } } }],
}))
</script>

<template>
  <DashEmpty v-if="!peak" :title="t('dash-sa-activity-empty-title')" :text="t('dash-sa-activity-empty-text')" />

  <div v-else class="platform-chart">
    <ul class="platform-chart__legend">
      <li v-for="(name, index) in legend" :key="name">
        <span :style="{ background: COLORS[index] }" aria-hidden="true"></span>{{ name }}
      </li>
    </ul>

    <div class="platform-chart__plot" role="img" :aria-label="t('dash-sa-activity-alt')">
      <apexchart :key="language" class="apex-charts" type="bar" height="260" :options="options" :series="series" />
    </div>

    <details class="platform-chart__data">
      <summary>{{ t('dash-sa-activity-table') }}</summary>
      <table class="dash-table" :aria-label="t('dash-sa-activity-title')">
        <thead>
          <tr>
            <th scope="col">{{ t('dash-sa-month') }}</th>
            <th v-for="name in legend" :key="name" scope="col" class="is-number">{{ name }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.key">
            <th scope="row">{{ row.label }}</th>
            <td class="is-number">{{ formatNumber(row.enrollments) }}</td>
            <td class="is-number">{{ formatNumber(row.completions) }}</td>
          </tr>
        </tbody>
      </table>
    </details>
  </div>
</template>

<style scoped lang="scss">
.platform-chart { padding: 16px 20px 0; }
.platform-chart__plot { min-height: 260px; }

.platform-chart__legend {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 20px;
  font-size: 0.8125rem;

  li { display: inline-flex; gap: 8px; align-items: center; }
  span { width: 10px; height: 10px; flex: none; border-radius: 2px; }
}

.platform-chart :deep(.apexcharts-canvas) {
  .apexcharts-text { fill: var(--dash-text); }
  .apexcharts-gridline { stroke: var(--dash-line); }
  .apexcharts-tooltip { color: var(--dash-ink); font-size: 0.8125rem; }
}

.platform-chart__data {
  margin: 8px -20px 0;
  border-top: 1px solid var(--dash-line);

  summary {
    min-height: 44px;
    padding: 12px 20px;
    color: var(--dash-accent-text);
    font-size: 0.8125rem;
    font-weight: 600;
    cursor: pointer;

    &:hover { text-decoration: underline; }
  }
}

#layout-wrapper .dash .platform-chart__data .dash-table {
  thead th { white-space: normal; }
  tbody th { color: var(--dash-ink); font-weight: 500; }
  tbody tr:last-child th { border-bottom: 0; }
}

@media (max-width: 575.98px) {
  .platform-chart { padding: 12px 14px 0; }
  .platform-chart__data { margin-inline: -14px; }
  .platform-chart__data summary { padding-inline: 14px; }
}
</style>
