<script setup>
import { computed } from 'vue'
import DashPanel from './DashPanel.vue'
import KpiChange from './KpiChange.vue'
import KpiFigure from './KpiFigure.vue'
import { useDashboard } from '@/composables/useDashboard'
import { useKpiFormat } from './KpiFormat'

const props = defineProps({ kpis: { type: Object, default: () => ({}) } })

const { t, formatNumber } = useDashboard()
const { hasValue, formatRate, pluralize } = useKpiFormat()

const ratio = (key, rate) => pluralize(key, rate.denominator, { done: formatNumber(rate.numerator) })

const items = computed(() => {
  const { completions = {}, hours = {}, pass_rate: pass = {}, approval_days: approval = {} } = props.kpis
  const first = pass.first_attempt ?? {}
  const decided = rate => pluralize('dash-kpi-requests-decided', rate.denominator)

  return [
    {
      key: 'completions',
      label: t('dash-sa-completions'),
      value: formatNumber(completions.value),
      raw: completions.value ?? 0,
      previous: completions.previous?.value,
      previousLabel: formatNumber(completions.previous?.value),
      emptyLabel: t('dash-kpi-completions-no-earlier'),
    },
    {
      key: 'hours',
      label: t('dash-kpi-hours'),
      value: pluralize('dash-kpi-hours-value', hours.value),
      details: [t('dash-kpi-hours-detail')],
      raw: hours.value ?? 0,
      previous: hours.previous?.value,
      previousLabel: pluralize('dash-kpi-hours-value', hours.previous?.value),
      emptyLabel: t('dash-kpi-hours-no-earlier'),
    },
    {
      key: 'pass_rate',
      label: t('dash-kpi-pass-rate'),
      value: hasValue(pass.value) ? formatRate(pass.value) : '',
      reason: t('dash-kpi-pass-reason'),
      details: [
        ratio('dash-kpi-exams-ratio', pass),
        hasValue(first.value)
          ? t('dash-kpi-first-attempt', { rate: formatRate(first.value), ratio: ratio('dash-kpi-ratio', first) })
          : t('dash-kpi-first-attempt-none'),
      ],
      raw: pass.value,
      previous: pass.previous?.value,
      previousLabel: hasValue(pass.previous?.value)
        ? `${formatRate(pass.previous.value)} (${ratio('dash-kpi-ratio', pass.previous)})`
        : '',
      emptyLabel: t('dash-kpi-pass-no-earlier'),
      unit: 'points',
      better: 'up',
    },
    {
      key: 'approval_days',
      label: t('dash-kpi-approval'),
      value: hasValue(approval.value) ? pluralize('dash-kpi-days-value', approval.value) : '',
      reason: t('dash-kpi-approval-reason'),
      details: [decided(approval)],
      raw: approval.value,
      previous: approval.previous?.value,
      previousLabel: hasValue(approval.previous?.value)
        ? `${pluralize('dash-kpi-days-value', approval.previous.value)} (${decided(approval.previous)})`
        : '',
      emptyLabel: t('dash-kpi-approval-no-earlier'),
      unit: 'days',
      better: 'down',
    },
  ]
})
</script>

<template>
  <DashPanel :title="t('dash-kpi-period-title')" flush>
    <dl class="kpi-strip">
      <KpiFigure
        v-for="item in items"
        :key="item.key"
        :label="item.label"
        :value="item.value"
        :details="item.details"
        :reason="item.reason"
      >
        <KpiChange
          :value="item.raw"
          :previous="item.previous"
          :previous-label="item.previousLabel"
          :empty-label="item.emptyLabel"
          :unit="item.unit"
          :better="item.better"
        />
      </KpiFigure>
    </dl>
  </DashPanel>
</template>

<style scoped lang="scss">
// The 1px gaps over the line color draw the rules between figures at every column count.
.kpi-strip {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 1px;
  overflow: hidden;
  border-radius: 0 0 8px 8px;
  background: var(--dash-line);
}

@container (min-width: 440px) {
  .kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

@container (min-width: 880px) {
  .kpi-strip { grid-template-columns: repeat(4, minmax(0, 1fr)); }
}
</style>
