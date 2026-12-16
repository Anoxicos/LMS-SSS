<script setup>
import { Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import DashStatus from './DashStatus.vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  requests: { type: Array, required: true },
  label: { type: String, required: true },
})

const { t, formatDate, formatNumber } = useDashboard()

const hasLinks = computed(() => props.requests.some(item => item.url))

const period = item => (item.start_date || item.end_date
  ? t('dash-ad-period', { start: formatDate(item.start_date), end: formatDate(item.end_date) })
  : '-')
</script>

<template>
  <!-- Explicit roles keep the table semantics when the narrow layout changes the display of its elements. -->
  <div class="company-requests">
    <table class="dash-table" role="table" :aria-label="label">
      <thead role="rowgroup">
        <tr role="row">
          <th scope="col" role="columnheader">{{ t('ui-reference') }}</th>
          <th scope="col" role="columnheader">{{ t('ui-course') }}</th>
          <th scope="col" role="columnheader" class="is-number">{{ t('ui-learners') }}</th>
          <th scope="col" role="columnheader">{{ t('ui-period') }}</th>
          <th scope="col" role="columnheader">{{ t('ui-submitted') }}</th>
          <th scope="col" role="columnheader">{{ t('ui-status') }}</th>
          <th v-if="hasLinks" scope="col" role="columnheader">
            <span class="visually-hidden">{{ t('ui-action') }}</span>
          </th>
        </tr>
      </thead>
      <tbody role="rowgroup">
        <tr v-for="item in requests" :key="item.id" role="row" :class="{ 'is-pending': item.status === 'pending' }">
          <th scope="row" role="rowheader" class="company-requests__reference">{{ item.reference || '-' }}</th>
          <td role="cell" class="company-requests__course">{{ item.course?.title || t('dash-course-unavailable') }}</td>
          <td role="cell" class="is-number" :data-label="t('ui-learners')">{{ formatNumber(item.learners_count) }}</td>
          <td role="cell" :data-label="t('ui-period')">{{ period(item) }}</td>
          <td role="cell" :data-label="t('ui-submitted')">{{ formatDate(item.created_at) }}</td>
          <td role="cell" class="company-requests__status"><DashStatus :status="item.status" /></td>
          <td v-if="hasLinks" role="cell" class="company-requests__open">
            <Link
              v-if="item.url"
              :href="item.url"
              :aria-label="t('dash-ad-open-request', { reference: item.reference || '-' })"
            >{{ t('dash-ad-open') }}</Link>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped lang="scss">
.company-requests { position: relative; container-type: inline-size; }

#layout-wrapper .dash .dash-table {
  .company-requests__reference { color: var(--dash-ink); font-weight: 600; overflow-wrap: anywhere; }
  .company-requests__course { min-width: 140px; color: var(--dash-ink); overflow-wrap: anywhere; }
  tbody tr:last-child > * { border-bottom: 0; }
  .is-pending > * { background: color-mix(in srgb, var(--dash-warning-mark) 10%, transparent); }

  .company-requests__open a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 44px;
    min-height: 44px;
    margin: -8px 0;
    font-weight: 600;
  }
}

// Measured on the panel, not the viewport, because the sidebar takes a variable share of the width.
@container (max-width: 760px) {
  #layout-wrapper .dash .dash-table {
    &, tbody { display: block; }

    thead {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip-path: inset(50%);
      white-space: nowrap;
    }

    tbody tr {
      display: grid;
      grid-template-columns: minmax(0, 1fr) auto;
      gap: 4px 12px;
      align-items: center;
      padding: 12px 14px;
      border-bottom: 1px solid var(--dash-line);
    }

    tbody tr:last-child { border-bottom: 0; }
    tbody tr.is-pending { background: color-mix(in srgb, var(--dash-warning-mark) 10%, transparent); }
    tbody tr.is-pending > * { background: none; }

    tbody tr > * {
      grid-column: 1;
      min-width: 0;
      padding: 0;
      border: 0;
      background: none;
      text-align: left;
    }

    td[data-label]::before {
      content: attr(data-label) ': ';
      content: attr(data-label) ': ' / '';
    }

    tbody .company-requests__reference { grid-row: 1; }
    tbody .company-requests__status { grid-row: 1; grid-column: 2; justify-self: end; }
    tbody .company-requests__course { grid-column: 1 / -1; }

    tbody .company-requests__open { grid-row: 3 / span 3; grid-column: 2; place-self: end; }
    .company-requests__open a { justify-content: flex-end; margin: 0; }
  }
}
</style>
