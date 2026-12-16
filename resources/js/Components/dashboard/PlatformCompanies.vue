<script setup>
import { computed, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import DashPanel from './DashPanel.vue'
import DashAvatar from './DashAvatar.vue'
import DashEmpty from './DashEmpty.vue'
import DashStatus from './DashStatus.vue'
import { useId } from './useId'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  companies: { type: Array, default: () => [] },
  allUrl: { type: String, default: null },
})

const { t, count, formatNumber, toPercent, statusLabel } = useDashboard()

const PER_PAGE = 10
const id = useId('platform-companies')

const COLUMNS = [
  { key: 'name', label: 'ui-company' },
  { key: 'learners_count', label: 'ui-learners', number: true },
  { key: 'admins_count', label: 'dash-sa-admins', number: true },
  { key: 'pending_requests', label: 'dash-sa-pending-requests', number: true },
  { key: 'enrollments_count', label: 'ui-enrollments', number: true },
  { key: 'completion_rate', label: 'dash-sa-completion-rate', number: true },
  { key: 'status', label: 'ui-status' },
]

const search = ref('')
const status = ref('all')
const sortKey = ref('pending_requests')
const sortDirection = ref('descending')
const page = ref(1)

const note = computed(() => {
  const withoutAdmin = props.companies.filter(company => !company.admins_count).length
  const total = count('dash-sa-companies-count', props.companies.length)

  return withoutAdmin ? `${total}, ${t('dash-sa-companies-no-admin', { n: formatNumber(withoutAdmin) })}` : total
})

const normalize = value => String(value || '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

const filtered = computed(() => {
  const term = normalize(search.value.trim())

  return props.companies.filter(company =>
    (status.value === 'all' || company.status === status.value) &&
    (!term || normalize(company.name).includes(term) || normalize(company.email).includes(term)))
})

// A company without enrollments has no completion rate, which is different from a rate of zero.
const sortValue = company => {
  if (sortKey.value === 'completion_rate' && !company.enrollments_count) return null
  if (sortKey.value === 'status') return statusLabel(company.status)

  return company[sortKey.value]
}

const byName = (a, b) => String(a.name || '').localeCompare(String(b.name || ''), undefined, { numeric: true })

const sorted = computed(() => {
  const factor = sortDirection.value === 'ascending' ? 1 : -1
  const isNumber = COLUMNS.find(column => column.key === sortKey.value).number

  return [...filtered.value].sort((a, b) => {
    const [first, second] = [sortValue(a), sortValue(b)]

    if (first === null || second === null) return (first === null) - (second === null) || byName(a, b)

    const order = isNumber
      ? Number(first || 0) - Number(second || 0)
      : String(first || '').localeCompare(String(second || ''), undefined, { numeric: true })

    return order * factor || byName(a, b)
  })
})

const pageCount = computed(() => Math.max(1, Math.ceil(sorted.value.length / PER_PAGE)))
const rows = computed(() => sorted.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))

const range = computed(() => t('dash-sa-range', {
  from: formatNumber((page.value - 1) * PER_PAGE + 1),
  to: formatNumber(Math.min(page.value * PER_PAGE, sorted.value.length)),
  total: formatNumber(sorted.value.length),
}))

watch([search, status, sortKey, sortDirection], () => { page.value = 1 })
watch(pageCount, total => { page.value = Math.min(page.value, total) })

const sortBy = column => {
  if (sortKey.value === column.key) {
    sortDirection.value = sortDirection.value === 'ascending' ? 'descending' : 'ascending'
    return
  }

  sortKey.value = column.key
  sortDirection.value = column.number ? 'descending' : 'ascending'
}

const clearFilters = () => {
  search.value = ''
  status.value = 'all'
}
</script>

<template>
  <DashPanel :title="t('ui-companies')" :note="companies.length ? note : ''" flush>
    <template v-if="allUrl && companies.length" #actions>
      <Link :href="allUrl">{{ t('ui-all-companies') }}</Link>
    </template>

    <DashEmpty v-if="!companies.length" :title="t('dash-sa-companies-empty-title')" :text="t('dash-sa-companies-empty-text')">
      <Link v-if="allUrl" :href="allUrl" class="dash-btn">{{ t('ui-manage-companies') }}</Link>
    </DashEmpty>

    <div v-else class="platform-companies">
      <div class="platform-companies__filters">
        <div class="platform-companies__wide">
          <label :for="`${id}-search`">{{ t('dash-sa-search-label') }}</label>
          <input :id="`${id}-search`" v-model="search" type="search" class="form-control" autocomplete="off" />
        </div>
        <div class="platform-companies__wide">
          <label :for="`${id}-status`">{{ t('ui-status') }}</label>
          <select :id="`${id}-status`" v-model="status" class="form-select">
            <option value="all">{{ t('ui-all-statuses') }}</option>
            <option value="active">{{ statusLabel('active') }}</option>
            <option value="inactive">{{ statusLabel('inactive') }}</option>
          </select>
        </div>
        <!-- Stacked rows have no column headers to click, so sorting moves here. -->
        <div class="platform-companies__sort">
          <label :for="`${id}-sort`">{{ t('dash-sa-sort-by') }}</label>
          <select :id="`${id}-sort`" v-model="sortKey" class="form-select">
            <option v-for="column in COLUMNS" :key="column.key" :value="column.key">{{ t(column.label) }}</option>
          </select>
        </div>
        <div class="platform-companies__sort">
          <label :for="`${id}-order`">{{ t('dash-sa-order') }}</label>
          <select :id="`${id}-order`" v-model="sortDirection" class="form-select">
            <option value="ascending">{{ t('dash-sa-ascending') }}</option>
            <option value="descending">{{ t('dash-sa-descending') }}</option>
          </select>
        </div>
      </div>

      <DashEmpty v-if="!sorted.length" :title="t('dash-sa-no-match-title')" :text="t('dash-sa-no-match-text')">
        <button type="button" class="dash-btn" @click="clearFilters">{{ t('dash-sa-clear-filters') }}</button>
      </DashEmpty>

      <!-- Explicit roles keep the table semantics when CSS turns the rows into grids. -->
      <table v-else class="dash-table platform-companies__table" role="table" :aria-label="t('ui-companies')">
        <thead role="rowgroup">
          <tr role="row">
            <th
              v-for="column in COLUMNS"
              :key="column.key"
              scope="col"
              role="columnheader"
              :class="{ 'is-number': column.number }"
              :aria-sort="sortKey === column.key ? sortDirection : 'none'"
            >
              <button type="button" :class="{ 'is-sorted': sortKey === column.key }" @click="sortBy(column)">
                {{ t(column.label) }}
                <span aria-hidden="true">{{ sortKey === column.key && sortDirection === 'ascending' ? '▲' : '▼' }}</span>
              </button>
            </th>
            <th scope="col" role="columnheader"><span class="visually-hidden">{{ t('dash-sa-open') }}</span></th>
          </tr>
        </thead>
        <tbody role="rowgroup">
          <tr v-for="company in rows" :key="company.id" role="row">
            <th scope="row" role="rowheader">
              <span class="platform-companies__identity">
                <DashAvatar :name="company.name || ''" :src="company.logo_url || ''" logo />
                <span>
                  <strong>{{ company.name || '-' }}</strong>
                  <small v-if="company.email">{{ company.email }}</small>
                </span>
              </span>
            </th>
            <td role="cell" class="is-number">
              <span class="platform-companies__label">{{ t('ui-learners') }}</span>{{ formatNumber(company.learners_count) }}
            </td>
            <td role="cell" class="is-number">
              <span class="platform-companies__label">{{ t('dash-sa-admins') }}</span>
              <template v-if="company.admins_count">{{ formatNumber(company.admins_count) }}</template>
              <span v-else class="dash-status is-warning">{{ t('dash-sa-no-admin') }}</span>
            </td>
            <td role="cell" class="is-number" :class="{ 'is-pending': company.pending_requests }">
              <span class="platform-companies__label">{{ t('dash-sa-pending-requests') }}</span>{{ formatNumber(company.pending_requests) }}
            </td>
            <td role="cell" class="is-number">
              <span class="platform-companies__label">{{ t('ui-enrollments') }}</span>{{ formatNumber(company.enrollments_count) }}
            </td>
            <td role="cell" class="is-number">
              <span class="platform-companies__label">{{ t('dash-sa-completion-rate') }}</span>
              {{ company.enrollments_count ? `${toPercent(company.completion_rate)}%` : '-' }}
            </td>
            <td role="cell">
              <span class="platform-companies__label">{{ t('ui-status') }}</span><DashStatus :status="company.status || ''" />
            </td>
            <td role="cell" class="platform-companies__open">
              <Link
                v-if="company.action_url"
                :href="company.action_url"
                :aria-label="t('dash-sa-open-name', { name: company.name })"
              >{{ t('dash-sa-open') }}</Link>
            </td>
          </tr>
        </tbody>
      </table>

      <div v-if="sorted.length" class="platform-companies__foot">
        <p role="status">{{ range }}</p>
        <nav v-if="pageCount > 1" :aria-label="t('dash-sa-pages')">
          <button type="button" class="dash-btn" :disabled="page === 1" @click="page--">{{ t('t-previous-feminine') }}</button>
          <button type="button" class="dash-btn" :disabled="page === pageCount" @click="page++">{{ t('t-next-feminine') }}</button>
        </nav>
      </div>
    </div>
  </DashPanel>
</template>

<style scoped lang="scss">
// The sidebar changes the room available, so rows reflow on panel width and not on viewport width.
.platform-companies { container-type: inline-size; }

.platform-companies__filters {
  display: grid;
  grid-template-columns: minmax(0, 360px) minmax(0, 200px);
  gap: 12px 16px;
  padding: 14px 20px;
  border-bottom: 1px solid var(--dash-line);

  label { display: block; margin-bottom: 4px; font-size: 0.8125rem; font-weight: 600; }
}

.platform-companies__sort,
.platform-companies__label { display: none; }

#layout-wrapper .dash .platform-companies__table {
  thead th { white-space: normal; }
  tbody th { color: var(--dash-ink); font-weight: 400; }
  tbody tr:last-child th { border-bottom: 0; }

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
  .is-pending { color: var(--dash-ink); font-weight: 700; }
}

.platform-companies__identity {
  display: flex;
  gap: 12px;
  align-items: center;
  min-width: 0;

  > span:last-child { display: flex; flex-direction: column; min-width: 0; overflow-wrap: anywhere; }
  strong { font-weight: 600; }
  small { color: var(--dash-text); font-size: 0.8125rem; }
}

.platform-companies__open a {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  margin: -8px 0;
  font-weight: 600;
}

.platform-companies__foot {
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
  .platform-companies__filters { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .platform-companies__sort { display: block; }
  .platform-companies__label { display: block; color: var(--dash-text); font-size: 0.75rem; font-weight: 400; }

  #layout-wrapper .dash .platform-companies__table {
    display: block;

    thead { display: none; }
    tbody { display: block; }

    tbody tr {
      display: grid;
      grid-template-columns: repeat(6, minmax(0, 1fr));
      gap: 10px 12px;
      padding: 14px 20px;
      border-bottom: 1px solid var(--dash-line);

      &:last-child { border-bottom: 0; }
    }

    tbody :is(th, td) { display: block; padding: 0; border: 0; color: var(--dash-ink); text-align: left; }
    tbody th, .platform-companies__open { grid-column: 1 / -1; }
    .platform-companies__open:empty { display: none; }
    .platform-companies__open a { margin: -6px 0; }
    .dash-status { white-space: normal; }
  }
}

@container (max-width: 599.98px) {
  .platform-companies__wide { grid-column: 1 / -1; }
  .platform-companies__filters,
  .platform-companies__foot { padding-inline: 14px; }

  #layout-wrapper .dash .platform-companies__table tbody tr {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    padding-inline: 14px;
  }
}
</style>
