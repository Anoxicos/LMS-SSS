<script setup>
import { computed } from 'vue'
import DashPanel from './DashPanel.vue'
import KpiChange from './KpiChange.vue'
import KpiMonthTable from './KpiMonthTable.vue'
import { useDashboard } from '@/composables/useDashboard'
import { currentLanguage, useKpiFormat } from './KpiFormat'

const props = defineProps({
  kpi: { type: Object, default: () => ({}) },
  months: { type: Array, default: () => [] },
})

const { t, formatMonth, formatNumber } = useDashboard()
const { hasValue, formatRate, formatFullMonth, pluralize, axisLabels } = useKpiFormat()

// Apex needs literal colors. Same hue as the first series on the dashboard, readable on both panel surfaces.
const COLOR = '#1f5cff'

const hasRate = computed(() => hasValue(props.kpi.value))
const previous = computed(() => props.kpi.previous ?? {})

const ratio = (key, rate) => pluralize(key, rate.denominator, { done: formatNumber(rate.numerator) })
const previousLabel = computed(() => (hasValue(previous.value.value)
  ? `${formatRate(previous.value.value)} (${ratio('dash-kpi-ratio', previous.value)})`
  : ''))

const rows = computed(() => props.months.map(month => ({
  key: month.key,
  label: formatMonth(month.key),
  month: month.partial ? t('dash-kpi-partial', { month: formatFullMonth(month.key) }) : formatFullMonth(month.key),
  value: hasValue(month.on_time_rate) ? Number(month.on_time_rate) : null,
  rate: hasValue(month.on_time_rate) ? formatRate(month.on_time_rate) : t('dash-kpi-no-deadlines'),
  due: formatNumber(month.on_time_denominator),
  tooltip: hasValue(month.on_time_rate)
    ? `${formatRate(month.on_time_rate)} (${pluralize('dash-kpi-due-count', month.on_time_denominator)})`
    : t('dash-kpi-no-deadlines'),
})))

// One point is not a trend, and the large figure already says it.
const hasTrend = computed(() => rows.value.filter(row => row.value !== null).length > 1)
const hasPartial = computed(() => props.months.some(month => month.partial))

// Apex caches formatted labels, so a new language or set of months remounts the chart.
const chartKey = computed(() => `${currentLanguage()}-${rows.value.map(row => row.key).join()}`)

const series = computed(() => [{ name: t('dash-kpi-on-time'), data: rows.value.map(row => row.value) }])

const options = computed(() => ({
  chart: {
    type: 'line',
    fontFamily: 'inherit',
    toolbar: { show: false },
    zoom: { enabled: false },
    animations: { enabled: false },
    parentHeightOffset: 0,
  },
  colors: [COLOR],
  stroke: { width: 2, curve: 'straight' },
  markers: { size: 4, strokeWidth: 0, hover: { size: 6 } },
  dataLabels: { enabled: false },
  legend: { show: false },
  grid: { strokeDashArray: 0, padding: { top: 0, right: 12, bottom: 0, left: 12 } },
  xaxis: {
    categories: axisLabels(rows.value.map(row => row.label)),
    axisBorder: { show: false },
    axisTicks: { show: false },
    tooltip: { enabled: false },
    labels: { rotate: 0, style: { fontSize: '12px' } },
  },
  yaxis: {
    min: 0,
    max: 100,
    tickAmount: 4,
    labels: { formatter: value => formatRate(value), style: { fontSize: '12px' } },
  },
  tooltip: {
    shared: true,
    intersect: false,
    x: { formatter: (value, { dataPointIndex } = {}) => rows.value[dataPointIndex]?.month ?? '' },
    y: { formatter: (value, { dataPointIndex } = {}) => rows.value[dataPointIndex]?.tooltip ?? formatRate(value) },
  },
}))

const columns = computed(() => [
  { key: 'rate', label: t('dash-kpi-on-time') },
  { key: 'due', label: t('dash-kpi-trainings-due') },
])
</script>

<template>
  <DashPanel :title="t('dash-kpi-on-time')" :note="t('dash-kpi-on-time-note')" flush>
    <div class="kpi-focal">
      <div class="kpi-focal__figure">
        <template v-if="hasRate">
          <p class="kpi-focal__value">{{ formatRate(kpi.value) }}</p>
          <p class="kpi-focal__basis">{{ ratio('dash-kpi-on-time-basis', kpi) }}</p>
        </template>
        <template v-else>
          <p class="kpi-focal__value is-missing">{{ t('dash-kpi-no-data') }}</p>
          <p class="kpi-focal__basis">{{ t('dash-kpi-on-time-reason') }}</p>
        </template>
        <KpiChange
          :value="kpi.value"
          :previous="previous.value"
          :previous-label="previousLabel"
          :empty-label="t('dash-kpi-on-time-no-earlier')"
          unit="points"
          better="up"
        />
      </div>

      <div class="kpi-focal__trend">
        <h3>{{ t('dash-kpi-on-time-by-month') }}</h3>
        <div v-if="hasTrend" class="kpi-focal__plot" role="img" :aria-label="t('dash-kpi-on-time-alt')">
          <apexchart :key="chartKey" class="apex-charts" type="line" height="220" :options="options" :series="series" />
        </div>
        <p v-else class="kpi-focal__no-trend">{{ t('dash-kpi-on-time-no-trend') }}</p>
        <p v-if="hasTrend && hasPartial" class="kpi-focal__hint">{{ t('dash-kpi-partial-hint') }}</p>
      </div>
    </div>

    <KpiMonthTable v-if="rows.length" :columns="columns" :rows="rows" :label="t('dash-kpi-on-time-by-month')" />
  </DashPanel>
</template>

<style scoped lang="scss">
.kpi-focal { display: grid; gap: 20px; padding: 20px; }
.kpi-focal__figure { min-width: 0; }

.kpi-focal__value {
  color: var(--dash-ink);
  font-size: clamp(2.5rem, 2rem + 2.4vw, 3.5rem);
  font-weight: 700;
  line-height: 1.05;
  letter-spacing: -0.025em;

  &.is-missing { font-size: 1.75rem; letter-spacing: -0.01em; }
}

.kpi-focal__basis { margin: 8px 0 16px; color: var(--dash-ink); font-size: 0.9375rem; }

.kpi-focal__trend {
  min-width: 0;

  h3 { color: var(--dash-ink); font-size: 0.8125rem; font-weight: 600; }
}

.kpi-focal__plot { min-height: 220px; }
.kpi-focal__no-trend { max-width: 60ch; margin-top: 8px; font-size: 0.875rem; }
.kpi-focal__hint { font-size: 0.8125rem; }

.kpi-focal__plot :deep(.apexcharts-canvas) {
  .apexcharts-text { fill: var(--dash-text); }
  .apexcharts-gridline { stroke: var(--dash-line); }
  .apexcharts-tooltip { color: var(--dash-ink); font-size: 0.8125rem; }
}

@container (min-width: 760px) {
  .kpi-focal { grid-template-columns: minmax(220px, 1fr) minmax(0, 2.2fr); gap: 32px; }
}

@media (max-width: 575.98px) {
  .kpi-focal { padding: 14px; }
}
</style>
