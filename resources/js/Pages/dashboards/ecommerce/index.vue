<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import Layout from '@/Layouts/main.vue'
import DashAvatar from '@/Components/dashboard/DashAvatar.vue'
import DashDeadlines from '@/Components/dashboard/DashDeadlines.vue'
import DashEmpty from '@/Components/dashboard/DashEmpty.vue'
import DashFigures from '@/Components/dashboard/DashFigures.vue'
import DashPanel from '@/Components/dashboard/DashPanel.vue'
import DashStatus from '@/Components/dashboard/DashStatus.vue'
import PlatformActivityChart from '@/Components/dashboard/PlatformActivityChart.vue'
import PlatformCompanies from '@/Components/dashboard/PlatformCompanies.vue'
import PlatformRequests from '@/Components/dashboard/PlatformRequests.vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  stats: { type: Object, default: () => ({}) },
  pendingRequests: { type: Array, default: () => [] },
  pendingIndividualRequests: { type: Array, default: () => [] },
  deadlines: { type: Array, default: () => [] },
  deadlineCounts: { type: Object, default: () => ({}) },
  monthlyActivity: { type: Array, default: () => [] },
  companies: { type: Array, default: () => [] },
  recentEnrollments: { type: Array, default: () => [] },
  links: { type: Object, default: () => ({}) },
  permissions: { type: Object, default: () => ({}) },
})

const { t, count, formatDate, formatNumber, formatToday, toPercent } = useDashboard()

const pendingTotal = computed(() =>
  (props.stats.requests?.pending || 0) + (props.stats.individual_requests?.pending || 0))

const deadlineNote = computed(() => {
  const { overdue = 0, due_soon: dueSoon = 0 } = props.deadlineCounts

  if (!overdue && !dueSoon) return ''

  const key = overdue + dueSoon > props.deadlines.length ? 'dash-sa-deadlines-note-more' : 'dash-sa-deadlines-note'

  return t(key, {
    overdue: formatNumber(overdue),
    soon: formatNumber(dueSoon),
    shown: formatNumber(props.deadlines.length),
  })
})

const figures = computed(() => {
  const { companies = {}, users = {}, enrollments = {}, courses = {}, exams = {}, certificates = 0 } = props.stats

  return [
    {
      key: 'companies',
      label: t('dash-sa-active-companies'),
      value: companies.active,
      detail: count('dash-sa-inactive-count', companies.inactive || 0),
      href: props.links.companies,
    },
    {
      key: 'learners',
      label: t('ui-learners'),
      value: users.learners,
      detail: count('dash-sa-admins-count', users.admins || 0),
      href: props.links.learners,
    },
    {
      key: 'enrollments',
      label: t('ui-enrollments'),
      value: enrollments.total,
      detail: count('dash-sa-completed-count', enrollments.completed || 0),
    },
    {
      key: 'progress',
      label: t('ui-average-progress'),
      value: toPercent(enrollments.average_progress),
      suffix: '%',
      detail: t('dash-sa-progress-scope'),
    },
    {
      key: 'courses',
      label: t('dash-sa-published-courses'),
      value: courses.published,
      detail: `${count('dash-sa-drafts-count', courses.draft || 0)}, ${t('dash-sa-scorm-count', { n: formatNumber(courses.scorm) })}`,
      href: props.links.courses,
    },
    {
      key: 'certificates',
      label: t('ui-certificates'),
      value: certificates,
      detail: count('dash-sa-exams-passed', exams.passed || 0),
    },
  ]
})

// The layout's pending-requests popup is off on this page, so the queue itself has to stay current.
const REFRESH_MS = 2 * 60 * 1000
let refreshTimer = null

onMounted(() => {
  refreshTimer = window.setInterval(() => {
    if (!document.hidden) router.reload({ showProgress: false })
  }, REFRESH_MS)
})

onBeforeUnmount(() => window.clearInterval(refreshTimer))
</script>

<template>
  <Layout>
    <Head :title="t('dash-sa-title')" />

    <div class="dash">
      <header class="dash-head">
        <div>
          <h1>{{ t('dash-sa-title') }}</h1>
          <p>{{ formatToday() }}</p>
        </div>
        <div v-if="links.requests || links.companies" class="dash-head__actions">
          <Link v-if="links.requests" :href="links.requests" class="dash-btn dash-btn--primary">{{ t('ui-review-requests') }}</Link>
          <Link v-if="links.companies" :href="links.companies" class="dash-btn">{{ t('ui-manage-companies') }}</Link>
        </div>
      </header>

      <div :class="{ 'dash-split': permissions.read_requests }">
        <PlatformRequests
          v-if="permissions.read_requests"
          :requests="pendingRequests"
          :individual-requests="pendingIndividualRequests"
          :total="pendingTotal"
          :all-url="links.requests"
          :individual-url="links.individual_requests"
        />

        <DashPanel :title="t('dash-sa-deadlines-title')" :note="deadlineNote" flush>
          <DashDeadlines v-if="deadlines.length" :items="deadlines" show-company />
          <DashEmpty v-else :title="t('dash-sa-deadlines-empty-title')" :text="t('dash-sa-deadlines-empty-text')" />
        </DashPanel>
      </div>

      <DashFigures :items="figures" :label="t('dash-sa-figures-label')" />

      <PlatformCompanies v-if="permissions.read_companies" :companies="companies" :all-url="links.companies" />

      <div class="dash-split">
        <DashPanel :title="t('dash-sa-activity-title')" :note="t('dash-sa-activity-note')" flush>
          <PlatformActivityChart :months="monthlyActivity" />
        </DashPanel>

        <DashPanel :title="t('dash-sa-latest-title')" flush>
          <ul v-if="recentEnrollments.length" class="dash-queue">
            <li v-for="enrollment in recentEnrollments" :key="enrollment.id" class="dash-queue__row platform-enrollment">
              <DashAvatar :name="enrollment.learner?.name || ''" :src="enrollment.learner?.photo_url || ''" />
              <div class="dash-queue__main">
                <span class="dash-queue__title">{{ enrollment.learner?.name || t('dash-sa-learner-unavailable') }}</span>
                <span class="dash-queue__text">{{ enrollment.course?.title || t('dash-course-unavailable') }}</span>
                <span class="dash-queue__meta">
                  <template v-if="enrollment.company">{{ enrollment.company.name }}, </template>{{ formatDate(enrollment.created_at) }}
                </span>
              </div>
              <DashStatus :status="enrollment.status || ''" />
            </li>
          </ul>
          <DashEmpty v-else :title="t('dash-sa-latest-empty-title')" :text="t('dash-sa-latest-empty-text')" />
        </DashPanel>
      </div>
    </div>
  </Layout>
</template>

<style scoped lang="scss">
.dash .platform-enrollment { grid-template-columns: 36px minmax(0, 1fr) auto; }
</style>
