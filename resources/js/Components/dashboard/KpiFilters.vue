<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { useId } from './useId'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  filters: { type: Object, required: true },
  companies: { type: Array, default: () => [] },
  courses: { type: Array, default: () => [] },
  showCompany: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['update:busy'])

const { t, formatDate } = useDashboard()

const PAGE_PATH = '/kpis'
const DEFAULT_PERIOD = '90d'
const MAX_DAYS = 731
const PERIODS = ['30d', '90d', '12m', 'ytd', 'custom']

const id = useId('kpi-filters')
const periodField = ref(null)

const fromFilters = filters => ({
  period: filters.period || DEFAULT_PERIOD,
  from: filters.from || '',
  to: filters.to || '',
  company: filters.company || '',
  course: filters.course || '',
})

const form = reactive(fromFilters(props.filters))
const errors = ref({ ...usePage().props.errors })
const failed = ref(false)
const announcement = ref('')

const today = computed(() => {
  const now = new Date()

  return [now.getFullYear(), now.getMonth() + 1, now.getDate()].map(part => String(part).padStart(2, '0')).join('-')
})

const isFiltered = computed(() => {
  const { period, company, course } = props.filters

  return Boolean((period && period !== DEFAULT_PERIOD) || (props.showCompany && company) || course)
})

// Defaults stay out of the query string, so a shared link shows only what was chosen.
const toQuery = ({ period, from, to, company, course }) => ({
  ...(period !== DEFAULT_PERIOD && { period }),
  ...(period === 'custom' && { from, to }),
  ...(props.showCompany && company && { company }),
  ...(course && { course }),
})

const validateDates = () => {
  const found = {}

  if (!form.from) found.from = t('dash-kpi-error-from-required')
  if (!form.to) found.to = t('dash-kpi-error-to-required')
  else if (form.to > today.value) found.to = t('dash-kpi-error-to-future')
  else if (form.from && form.from > form.to) found.to = t('dash-kpi-error-order')
  // Date-only strings parse as UTC, so a clock change inside the range cannot shift the number of days.
  else if (form.from && (Date.parse(form.to) - Date.parse(form.from)) / 864e5 + 1 > MAX_DAYS) {
    found.to = t('dash-kpi-error-too-long')
  }

  return found
}

let visit = 0

const load = () => {
  errors.value = form.period === 'custom' ? validateDates() : {}
  failed.value = false
  if (Object.keys(errors.value).length) return

  // A newer visit cancels the one in progress, whose onFinish must not end the busy state.
  const current = ++visit

  router.get(PAGE_PATH, toQuery(form), {
    preserveScroll: true,
    preserveState: true,
    onStart: () => {
      announcement.value = ''
      emit('update:busy', true)
    },
    onSuccess: page => {
      Object.assign(form, fromFilters(page.props.filters))
      announcement.value = t('dash-kpi-updated', {
        from: formatDate(page.props.filters.from),
        to: formatDate(page.props.filters.to),
      })
    },
    onError: received => { errors.value = received },
    onFinish: () => { if (current === visit) emit('update:busy', false) },
  })
}

// Custom waits for its dates and the Apply button, prefilled with the range on screen.
const changePeriod = () => {
  if (form.period !== 'custom') {
    load()
    return
  }

  errors.value = {}
  form.from = props.filters.from || ''
  form.to = props.filters.to || ''
}

const clearFilters = async () => {
  Object.assign(form, { period: DEFAULT_PERIOD, company: '', course: '' })
  load()
  await nextTick()
  // The button disappears once the filters are gone, so focus moves to a control that stays.
  periodField.value?.focus()
}

const clearError = field => {
  const { [field]: removed, ...rest } = errors.value
  errors.value = rest
}

// Without these, Inertia shows a server error in a modal and says nothing about a lost connection.
const stops = []
const handleFailure = () => {
  if (!props.busy) return undefined

  failed.value = true
  return false
}

onMounted(() => { stops.push(router.on('invalid', handleFailure), router.on('exception', handleFailure)) })
onBeforeUnmount(() => stops.forEach(stop => stop()))
</script>

<template>
  <form class="kpi-filters" :aria-label="t('dash-kpi-filters')" novalidate @submit.prevent="load">
    <div class="kpi-filters__row">
      <div class="kpi-filters__field">
        <label :for="`${id}-period`">{{ t('ui-period') }}</label>
        <select
          :id="`${id}-period`"
          ref="periodField"
          v-model="form.period"
          class="form-select"
          :class="{ 'is-invalid': errors.period }"
          :aria-invalid="errors.period ? 'true' : undefined"
          :aria-describedby="errors.period ? `${id}-period-error` : undefined"
          @change="changePeriod"
        >
          <option v-for="period in PERIODS" :key="period" :value="period">{{ t(`dash-kpi-period-${period}`) }}</option>
        </select>
        <p v-if="errors.period" :id="`${id}-period-error`" class="kpi-filters__error" role="alert">{{ errors.period }}</p>
      </div>

      <template v-if="form.period === 'custom'">
        <div v-for="field in ['from', 'to']" :key="field" class="kpi-filters__field is-date">
          <label :for="`${id}-${field}`">{{ t(`dash-kpi-${field}`) }}</label>
          <input
            :id="`${id}-${field}`"
            v-model="form[field]"
            type="date"
            class="form-control"
            :class="{ 'is-invalid': errors[field] }"
            :max="today"
            required
            :aria-invalid="errors[field] ? 'true' : undefined"
            :aria-describedby="errors[field] ? `${id}-${field}-error` : undefined"
            @input="clearError(field)"
          />
          <p v-if="errors[field]" :id="`${id}-${field}-error`" class="kpi-filters__error" role="alert">{{ errors[field] }}</p>
        </div>
        <button type="submit" class="dash-btn kpi-filters__button">{{ t('dash-kpi-apply') }}</button>
      </template>

      <div v-if="showCompany" class="kpi-filters__field">
        <label :for="`${id}-company`">{{ t('ui-company') }}</label>
        <select :id="`${id}-company`" v-model="form.company" class="form-select" @change="load">
          <option value="">{{ t('ui-all-companies') }}</option>
          <option v-for="company in companies" :key="company.hashid" :value="company.hashid">{{ company.name }}</option>
        </select>
        <p v-if="errors.company" class="kpi-filters__error" role="alert">{{ errors.company }}</p>
      </div>

      <div class="kpi-filters__field">
        <label :for="`${id}-course`">{{ t('ui-course') }}</label>
        <select :id="`${id}-course`" v-model="form.course" class="form-select" @change="load">
          <option value="">{{ t('dash-kpi-all-courses') }}</option>
          <option v-for="course in courses" :key="course.hashid" :value="course.hashid">{{ course.title }}</option>
        </select>
        <p v-if="errors.course" class="kpi-filters__error" role="alert">{{ errors.course }}</p>
      </div>

      <button v-if="isFiltered" type="button" class="dash-btn kpi-filters__button" @click="clearFilters">
        {{ t('dash-sa-clear-filters') }}
      </button>
    </div>

    <p class="kpi-filters__state" role="status">
      <span v-if="busy" class="kpi-filters__busy">{{ t('dash-kpi-updating') }}</span>
      <span v-else class="visually-hidden">{{ announcement }}</span>
    </p>

    <div v-if="failed" class="kpi-filters__failure" role="alert">
      <p>{{ t('dash-kpi-failed') }}</p>
      <button type="button" class="dash-btn" @click="load">{{ t('dash-kpi-retry') }}</button>
    </div>
  </form>
</template>

<style scoped lang="scss">
.kpi-filters {
  position: relative;
  container-type: inline-size;
  min-width: 0;
  padding: 14px 20px 16px;
  border: 1px solid var(--dash-line);
  border-radius: 8px;
  background: var(--dash-surface);

  label { display: block; margin-bottom: 4px; color: var(--dash-ink); font-size: 0.8125rem; font-weight: 600; line-height: 1.5; }
  .form-select, .form-control { min-height: 44px; }
}

.kpi-filters__row { display: flex; flex-wrap: wrap; gap: 12px 16px; align-items: flex-start; }

.kpi-filters__field {
  flex: 1 1 190px;
  min-width: 0;
  max-width: 280px;

  &.is-date { flex: 0 1 160px; }
}

// One label line down, so buttons stay level with the fields even when an error shows under one.
.kpi-filters__button { margin-top: calc(0.8125rem * 1.5 + 4px); }
.kpi-filters__error { margin-top: 4px; color: var(--dash-danger); font-size: 0.8125rem; }

// On the label line, where it takes no space of its own and nothing moves when it appears.
.kpi-filters__state { position: absolute; top: 14px; right: 20px; font-size: 0.8125rem; }
.kpi-filters__busy { padding-left: 8px; background: var(--dash-surface); color: var(--dash-ink); font-weight: 600; }

.kpi-filters__failure {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  align-items: center;
  margin-top: 14px;
  padding-top: 14px;
  border-top: 1px solid var(--dash-line);

  p { flex: 1 1 260px; color: var(--dash-danger); font-size: 0.875rem; }
}

@container (max-width: 559.98px) {
  .kpi-filters__row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .kpi-filters__field { grid-column: 1 / -1; max-width: none; }
  .kpi-filters__field.is-date { grid-column: auto; }
  .kpi-filters__button { grid-column: 1 / -1; margin-top: 0; }
}

@media (max-width: 575.98px) {
  .kpi-filters { padding: 12px 14px 14px; }
  .kpi-filters__state { top: 12px; right: 14px; }
}
</style>
