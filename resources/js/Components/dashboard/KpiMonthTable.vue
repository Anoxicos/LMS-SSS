<script setup>
import { useDashboard } from '@/composables/useDashboard'

// columns: [{ key, label }], rows: [{ key, month, [column.key]: text }]
defineProps({
  columns: { type: Array, required: true },
  rows: { type: Array, required: true },
  label: { type: String, required: true },
})

const { t } = useDashboard()
</script>

<template>
  <details class="kpi-months">
    <summary>{{ t('dash-sa-activity-table') }}<span class="visually-hidden">: {{ label }}</span></summary>
    <table class="dash-table" :aria-label="label">
      <thead>
        <tr>
          <th scope="col">{{ t('dash-sa-month') }}</th>
          <th v-for="column in columns" :key="column.key" scope="col" class="is-number">{{ column.label }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.key">
          <th scope="row">{{ row.month }}</th>
          <td v-for="column in columns" :key="column.key" class="is-number">{{ row[column.key] }}</td>
        </tr>
      </tbody>
    </table>
  </details>
</template>

<style scoped lang="scss">
.kpi-months {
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

#layout-wrapper .dash .kpi-months .dash-table {
  thead th { white-space: normal; }
  tbody th { color: var(--dash-ink); font-weight: 500; }
  tbody tr:last-child th { border-bottom: 0; }
}

@media (max-width: 575.98px) {
  .kpi-months summary { padding-inline: 14px; }
}
</style>
