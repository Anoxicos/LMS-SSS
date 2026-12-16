<script setup>
import { computed, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import DashPanel from './DashPanel.vue'
import { useId } from './useId'
import { useDashboard } from '@/composables/useDashboard'
import { useKpiFormat } from './KpiFormat'

// rows: [{ hashid, label, url?, ...figures }]
const props = defineProps({
  note: { type: String, default: '' },
  title: { type: String, required: true },
  nameLabel: { type: String, required: true },
  pagesLabel: { type: String, required: true },
  rows: { type: Array, default: () => [] },
})

const { t, formatNumber } = useDashboard()
const { hasValue, formatRate, pluralize } = useKpiFormat()

const PER_PAGE = 10
const id = useId('kpi-table')

// `first` is the direction of the first click: the rows that need attention come on top.
const COLUMNS = [
  { key: 'label', first: 'ascending' },
  {
    key: 'on_time_rate',
    label: 'dash-kpi-on-time',
    first: 'ascending',
    of: 'on_time_denominator',
    ofLabel: 'dash-kpi-of-due',
    none: 'dash-kpi-no-deadlines',
  },
  { key: 'completions', label: 'dash-sa-completions', first: 'descending' },
  {
    key: 'pass_rate',
    label: 'dash-kpi-pass-rate',
    first: 'ascending',
    of: 'pass_denominator',
    ofLabel: 'dash-kpi-of-exams',
    none: 'dash-kpi-no-exams',
  },
  { key: 'overdue', label: 'dash-kpi-overdue-now', first: 'descending' },
  { key: 'assigned', label: 'dash-kpi-assigned-now', first: 'descending' },
]
const FIGURES = COLUMNS.slice(1)

const sortKey = ref('on_time_rate')
const sortDirection = ref('ascending')
const page = ref(1)

const columnLabel = column => (column.label ? t(column.label) : props.nameLabel)
const byLabel = (a, b) => String(a.label || '').localeCompare(String(b.label || ''), undefined, { numeric: true })

const sorted = computed(() => {
  const factor = sortDirection.value === 'ascending' ? 1 : -1
  const { of } = COLUMNS.find(column => column.key === sortKey.value)

  return [...props.rows].sort((a, b) => {
    if (sortKey.value === 'label') return byLabel(a, b) * factor

    const [first, second] = [a[sortKey.value], b[sortKey.value]]

    // Rows without a rate stay last in both directions: there is nothing to rank.
    if (!hasValue(first) || !hasValue(second)) return hasValue(second) - hasValue(first) || byLabel(a, b)

    // Equal rates put the larger group first, so 0 of 40 comes before 0 of 1.
    return (Number(first) - Number(second)) * factor || (of ? Number(b[of]) - Number(a[of]) : 0) || byLabel(a, b)
  })
})

const pageCount = computed(() => Math.max(1, Math.ceil(sorted.value.length / PER_PAGE)))
const visible = computed(() => sorted.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))

const range = computed(() => t('dash-sa-range', {
  from: formatNumber((page.value - 1) * PER_PAGE + 1),
  to: formatNumber(Math.min(page.value * PER_PAGE, sorted.value.length)),
  total: formatNumber(sorted.value.length),
}))

watch([() => props.rows, sortKey, sortDirection], () => { page.value = 1 })

const sortBy = column => {
  if (sortKey.value === column.key) {
    sortDirection.value = sortDirection.value === 'ascending' ? 'descending' : 'ascending'
    return
  }

  sortKey.value = column.key
  sortDirection.value = column.first
}
</script>

<template>
  <DashPanel :title="title" :note="rows.length ? [t('dash-kpi-table-note'), note].filter(Boolean).join(' ') : ''" flush>
    <slot v-if="!rows.length" name="empty" />

    <div v-else class="kpi-table">
      <!-- Stacked rows have no column headers to click, so sorting moves here. -->
      <div class="kpi-table__sort">
        <div>
          <label :for="`${id}-sort`">{{ t('dash-sa-sort-by') }}</label>
          <select :id="`${id}-sort`" v-model="sortKey" class="form-select">
            <option v-for="column in COLUMNS" :key="column.key" :value="column.key">{{ columnLabel(column) }}</option>
          </select>
        </div>
        <div>
          <label :for="`${id}-order`">{{ t('dash-sa-order') }}</label>
          <select :id="`${id}-order`" v-model="sortDirection" class="form-select">
            <option value="ascending">{{ t('dash-sa-ascending') }}</option>
            <option value="descending">{{ t('dash-sa-descending') }}</option>
          </select>
        </div>
      </div>

      <!-- Explicit roles keep the table semantics when CSS turns the rows into grids. -->
      <table class="dash-table kpi-table__table" role="table" :aria-label="title">
        <thead role="rowgroup">
          <tr role="row">
            <th
              v-for="column in COLUMNS"
              :key="column.key"
              scope="col"
              role="columnheader"
              :class="{ 'is-number': column.label }"
              :aria-sort="sortKey === column.key ? sortDirection : 'none'"
            >
              <button type="button" :class="{ 'is-sorted': sortKey === column.key }" @click="sortBy(column)">
                {{ columnLabel(column) }}
                <span aria-hidden="true">{{ sortKey === column.key && sortDirection === 'descending' ? '▼' : '▲' }}</span>
              </button>
            </th>
          </tr>
        </thead>
        <tbody role="rowgroup">
          <tr v-for="row in visible" :key="row.hashid" role="row">
            <th scope="row" role="rowheader">
              <Link v-if="row.url" :href="row.url">{{ row.label || '-' }}</Link>
              <template v-else>{{ row.label || '-' }}</template>
            </th>
            <td v-for="column in FIGURES" :key="column.key" role="cell" class="is-number">
              <span class="kpi-table__label">{{ columnLabel(column) }}</span>
              <template v-if="!column.of">{{ formatNumber(row[column.key]) }}</template>
              <template v-else-if="hasValue(row[column.key])">
                <strong>{{ formatRate(row[column.key]) }}</strong>
                <small>{{ pluralize(column.ofLabel, row[column.of]) }}</small>
              </template>
              <template v-else>
                {{ t('dash-kpi-no-data') }}
                <small>{{ t(column.none) }}</small>
              </template>
            </td>
          </tr>
        </tbody>
      </table>

      <div class="kpi-table__foot">
        <p role="status">{{ range }}</p>
        <nav v-if="pageCount > 1" :aria-label="pagesLabel">
          <button type="button" class="dash-btn" :disabled="page === 1" @click="page--">{{ t('t-previous-feminine') }}</button>
          <button type="button" class="dash-btn" :disabled="page === pageCount" @click="page++">{{ t('t-next-feminine') }}</button>
        </nav>
      </div>
    </div>
  </DashPanel>
</template>

<style scoped lang="scss">
// The sidebar changes the room available, so rows reflow on panel width and not on viewport width.
.kpi-table { container-type: inline-size; }

.kpi-table__sort {
  display: none;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px 16px;
  padding: 14px 20px;
  border-bottom: 1px solid var(--dash-line);

  label { display: block; margin-bottom: 4px; font-size: 0.8125rem; font-weight: 600; }
  .form-select { min-height: 44px; }
}

.kpi-table__label { display: none; }

#layout-wrapper .dash .kpi-table__table {
  thead th { white-space: normal; }
  tbody th { min-width: 160px; color: var(--dash-ink); font-weight: 600; overflow-wrap: anywhere; }
  tbody th a { display: inline-block; padding: 12px 0; margin: -12px 0; }
  tbody tr:last-child th { border-bottom: 0; }
  strong { color: var(--dash-ink); font-weight: 600; }
  small { display: block; color: var(--dash-text); font-size: 0.75rem; }

  thead button {
    display: inline-flex;
    gap: 6px;
    align-items: center;
    min-height: 44px;
    margin: -11px 0;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    text-align: inherit;
    cursor: pointer;

    &:hover { color: var(--dash-ink); text-decoration: underline; text-underline-offset: 3px; }
    &:active { color: var(--dash-accent-text); }
    span { font-size: 0.625rem; opacity: 0; }
    &.is-sorted { color: var(--dash-ink); }
    &.is-sorted span { opacity: 1; }
  }

  // Keeps the header text flush with the right-aligned numbers below it.
  .is-number button { flex-direction: row-reverse; }
}

.kpi-table__foot {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 16px;
  align-items: center;
  justify-content: space-between;
  min-height: 60px;
  padding: 8px 20px;
  border-top: 1px solid var(--dash-line);
  font-size: 0.8125rem;

  nav { display: flex; gap: 8px; }
  button:disabled { cursor: not-allowed; }
}

@container (max-width: 819.98px) {
  .kpi-table__sort { display: grid; }
  .kpi-table__label { display: block; color: var(--dash-text); font-size: 0.75rem; font-weight: 400; }

  #layout-wrapper .dash .kpi-table__table {
    display: block;

    thead { display: none; }
    tbody { display: block; }

    tbody tr {
      display: grid;
      grid-template-columns: repeat(5, minmax(0, 1fr));
      gap: 10px 12px;
      padding: 14px 20px;
      border-bottom: 1px solid var(--dash-line);

      &:last-child { border-bottom: 0; }
    }

    tbody :is(th, td) { display: block; min-width: 0; padding: 0; border: 0; color: var(--dash-ink); text-align: left; }
    tbody th { grid-column: 1 / -1; }
  }
}

@container (max-width: 599.98px) {
  .kpi-table__sort,
  .kpi-table__foot { padding-inline: 14px; }

  // Rates share the first line, plain counts the second.
  #layout-wrapper .dash .kpi-table__table tbody tr {
    grid-template-columns: repeat(6, minmax(0, 1fr));
    padding-inline: 14px;

    td { grid-column: span 2; order: 2; }
    td:nth-child(2), td:nth-child(4) { grid-column: span 3; order: 1; }
  }
}
</style>
