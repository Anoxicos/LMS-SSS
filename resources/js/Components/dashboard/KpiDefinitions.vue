<script setup>
import { useDashboard } from '@/composables/useDashboard'

const { t } = useDashboard()

const TERMS = [
  ['dash-kpi-def-period', 'dash-kpi-def-period-text'],
  ['dash-kpi-def-assigned', 'dash-kpi-def-assigned-text'],
  ['dash-kpi-on-time', 'dash-kpi-def-on-time-text'],
  ['dash-sa-completions', 'dash-kpi-def-completions-text'],
  ['dash-kpi-hours', 'dash-kpi-def-hours-text'],
  ['dash-kpi-pass-rate', 'dash-kpi-def-pass-text'],
  ['dash-kpi-approval', 'dash-kpi-def-approval-text'],
  ['dash-kpi-overdue', 'dash-kpi-def-overdue-text'],
  ['dash-kpi-def-renewals', 'dash-kpi-def-renewals-text'],
  ['dash-kpi-no-data', 'dash-kpi-def-no-data-text'],
]
</script>

<template>
  <details class="dash-panel kpi-definitions">
    <summary>{{ t('dash-kpi-definitions') }}</summary>
    <dl>
      <div v-for="[term, text] in TERMS" :key="term">
        <dt>{{ t(term) }}</dt>
        <dd>{{ t(text) }}</dd>
      </div>
    </dl>
  </details>
</template>

<style scoped lang="scss">
.kpi-definitions {
  container-type: inline-size;

  summary {
    min-height: 52px;
    padding: 14px 20px;
    color: var(--dash-ink);
    font-size: 1rem;
    font-weight: 600;
    cursor: pointer;

    &:hover { text-decoration: underline; text-underline-offset: 3px; }
  }

  dl { padding: 0 20px; border-top: 1px solid var(--dash-line); font-size: 0.875rem; }
  dl > div { padding: 12px 0; }
  dl > div + div { border-top: 1px solid var(--dash-line); }
  dt { color: var(--dash-ink); font-weight: 600; }
  dd { max-width: 75ch; }
}

@container (min-width: 700px) {
  .kpi-definitions dl > div { display: grid; grid-template-columns: 220px minmax(0, 1fr); gap: 24px; }
}

@media (max-width: 575.98px) {
  .kpi-definitions summary { padding-inline: 14px; }
  .kpi-definitions dl { padding-inline: 14px; }
}
</style>
