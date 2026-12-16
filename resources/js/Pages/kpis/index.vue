<script setup>
import { computed, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import Layout from '@/Layouts/main.vue'
import DashEmpty from '@/Components/dashboard/DashEmpty.vue'
import DashFigures from '@/Components/dashboard/DashFigures.vue'
import DashPanel from '@/Components/dashboard/DashPanel.vue'
import KpiCompletions from '@/Components/dashboard/KpiCompletions.vue'
import KpiDefinitions from '@/Components/dashboard/KpiDefinitions.vue'
import KpiFilters from '@/Components/dashboard/KpiFilters.vue'
import KpiOnTime from '@/Components/dashboard/KpiOnTime.vue'
import KpiStrip from '@/Components/dashboard/KpiStrip.vue'
import KpiTable from '@/Components/dashboard/KpiTable.vue'
import { useKpiFormat } from '@/Components/dashboard/KpiFormat'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  filters: { type: Object, default: () => ({}) },
  options: { type: Object, default: () => ({}) },
  scope: { type: Object, default: () => ({}) },
  kpis: { type: Object, default: () => ({}) },
  trend: { type: Array, default: () => [] },
  companies: { type: Array, default: () => [] },
  courses: { type: Array, default: () => [] },
  export_url: { type: String, default: null },
})

const { t, formatDate } = useDashboard()
const { pluralize } = useKpiFormat()

const busy = ref(false)

const scopeName = computed(() => {
  const selected = props.options.companies?.find(company => company.hashid === props.filters.company)

  return props.scope.company_name || selected?.name || t('ui-all-companies')
})

const courseTitle = computed(() =>
  props.options.courses?.find(course => course.hashid === props.filters.course)?.title ?? '')

const now = computed(() => {
  const { overdue_now: overdue = {}, renewals_now: renewals = {} } = props.kpis

  return [
    {
      key: 'overdue',
      label: t('dash-kpi-overdue'),
      value: overdue.value,
      detail: pluralize('dash-kpi-overdue-detail', overdue.open),
    },
    {
      key: 'expired',
      label: t('dash-kpi-expired'),
      value: renewals.expired,
      detail: t('dash-kpi-expired-detail'),
    },
    {
      key: 'expiring',
      label: t('dash-kpi-expiring'),
      value: renewals.expiring_90,
      detail: t('dash-kpi-expiring-detail'),
    },
  ]
})

const companyRows = computed(() => props.companies.map(company => ({ ...company, label: company.name })))
const courseRows = computed(() => props.courses.map(course => ({ ...course, label: course.title })))
</script>

<template>
  <Layout>
    <Head :title="t('dash-kpi-title')" />

    <div class="dash">
      <header class="dash-head">
        <div>
          <h1>{{ t('dash-kpi-title') }}</h1>
          <p class="kpi-scope">
            <strong>{{ scopeName }}</strong><template v-if="courseTitle">, {{ courseTitle }}</template>
          </p>
          <p>
            {{ t('dash-kpi-dates', { from: formatDate(filters.from), to: formatDate(filters.to) }) }}
            {{ t('dash-kpi-compared', { from: formatDate(filters.previous_from), to: formatDate(filters.previous_to) }) }}
          </p>
        </div>
        <div v-if="export_url" class="dash-head__actions">
          <a :href="export_url" class="dash-btn dash-btn--primary">{{ t('dash-kpi-export') }}</a>
        </div>
      </header>

      <KpiFilters
        v-model:busy="busy"
        :filters="filters"
        :companies="options.companies"
        :courses="options.courses"
        :show-company="Boolean(scope.is_super_admin)"
      />

      <div class="kpi-results" :class="{ 'is-busy': busy }" :aria-busy="busy">
        <KpiOnTime :kpi="kpis.on_time_rate" :months="trend" />
        <KpiStrip :kpis="kpis" />

        <DashPanel :title="t('dash-kpi-now-title')" :note="t('dash-kpi-now-note')" flush class="kpi-now">
          <DashFigures :items="now" :label="t('dash-kpi-now-title')" />
        </DashPanel>

        <KpiCompletions :months="trend" />

        <KpiTable
          v-if="scope.is_super_admin && companyRows.length"
          :title="t('dash-kpi-by-company')"
          :name-label="t('ui-company')"
          :pages-label="t('dash-sa-pages')"
          :note="t('dash-kpi-company-note')"
          :rows="companyRows"
        />

        <KpiTable
          :title="t('dash-kpi-by-course')"
          :name-label="t('ui-course')"
          :pages-label="t('dash-kpi-course-pages')"
          :rows="courseRows"
        >
          <template #empty>
            <DashEmpty
              :title="t('dash-kpi-courses-empty-title')"
              :text="t(scope.is_super_admin ? 'dash-kpi-courses-empty-platform' : 'dash-kpi-courses-empty-company')"
            />
          </template>
        </KpiTable>
      </div>

      <KpiDefinitions />
    </div>
  </Layout>
</template>

<style scoped lang="scss">
.kpi-scope strong { color: var(--dash-ink); font-weight: 600; }

.kpi-results {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: inherit;

  // The previous figures stay readable while the new ones load.
  &.is-busy { opacity: 0.55; }
}

// Extra space sets today's snapshot apart from the period figures around it.
.kpi-now {
  margin-block: 12px;

  :deep(.dash-figures) {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    border: 0;
    border-radius: 0 0 8px 8px;
  }

  :deep(.dash-figures__item) { padding-inline: 20px; }
}

@media (max-width: 575.98px) {
  .kpi-now :deep(.dash-figures) { grid-template-columns: minmax(0, 1fr); }
  .kpi-now :deep(.dash-figures__item) { padding-inline: 14px; }
}
</style>
