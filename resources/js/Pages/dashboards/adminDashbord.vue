<script setup>
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'

import Layout from '@/Layouts/main.vue'
import CompanyRequestsTable from '@/Components/dashboard/CompanyRequestsTable.vue'
import CompanyTrainingStatus from '@/Components/dashboard/CompanyTrainingStatus.vue'
import DashAvatar from '@/Components/dashboard/DashAvatar.vue'
import DashClock from '@/Components/dashboard/DashClock.vue'
import DashDeadlines from '@/Components/dashboard/DashDeadlines.vue'
import DashEmpty from '@/Components/dashboard/DashEmpty.vue'
import DashFigures from '@/Components/dashboard/DashFigures.vue'
import DashPanel from '@/Components/dashboard/DashPanel.vue'
import DashProgress from '@/Components/dashboard/DashProgress.vue'
import DashStatus from '@/Components/dashboard/DashStatus.vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  missingCompany: { type: Boolean, default: false },
  company: { type: Object, default: null },
  stats: { type: Object, default: () => ({}) },
  deadlines: { type: Array, default: () => [] },
  deadlineCounts: { type: Object, default: () => ({}) },
  renewals: { type: Array, default: () => [] },
  renewalsCount: { type: Number, default: 0 },
  recentRequests: { type: Array, default: () => [] },
  recentLearners: { type: Array, default: () => [] },
  links: { type: Object, default: () => ({}) },
  permissions: { type: Object, default: () => ({}) },
})

const { t, count, formatDate, formatToday } = useDashboard()

const allowed = (permission, href) => (props.permissions?.[permission] && href ? href : null)

const learnersHref = computed(() => allowed('read_learners', props.links?.learners))
const requestsHref = computed(() => allowed('read_requests', props.links?.requests))
const createHref = computed(() => allowed('create_request', props.links?.create_request))

const learners = computed(() => props.stats?.learners ?? {})
const requests = computed(() => props.stats?.requests ?? {})
const enrollments = computed(() => props.stats?.enrollments ?? {})
const exams = computed(() => props.stats?.exams ?? {})

const deadlineNote = computed(() => (props.deadlines.length
  ? t('dash-ad-deadline-note', {
    overdue: count('dash-ad-overdue', props.deadlineCounts?.overdue ?? 0),
    soon: count('dash-ad-due-soon', props.deadlineCounts?.due_soon ?? 0),
  })
  : ''))

const figures = computed(() => [
  {
    key: 'learners',
    label: t('dash-ad-active-learners'),
    value: learners.value.active,
    detail: learners.value.inactive ? count('dash-ad-inactive', learners.value.inactive) : '',
    href: learnersHref.value,
  },
  { key: 'courses', label: t('ui-assigned-courses'), value: enrollments.value.assigned_courses },
  {
    key: 'requests',
    label: t('ui-pending-requests'),
    value: requests.value.pending,
    detail: requests.value.total ? count('dash-ad-requests-total', requests.value.total) : '',
    href: requestsHref.value,
  },
  {
    key: 'exams',
    label: t('dash-ad-exams-passed'),
    value: exams.value.passed,
    detail: exams.value.total ? count('dash-ad-exams-failed', exams.value.failed ?? 0) : '',
  },
  { key: 'certificates', label: t('ui-certificates'), value: props.stats?.certificates },
])
</script>

<template>
  <Layout>
    <Head :title="t('ui-company-dashboard')" />

    <div class="dash">
      <header class="dash-head">
        <div class="company-identity">
          <DashAvatar v-if="company" :name="company.name" :src="company.logo_url" logo />
          <div>
            <h1>{{ company?.name || t('ui-company-dashboard') }}</h1>
            <div class="company-identity__line">
              <p>{{ formatToday() }}</p>
              <DashStatus v-if="company && company.status !== 'active'" :status="company.status" />
            </div>
          </div>
        </div>

        <div v-if="!missingCompany && (createHref || learnersHref)" class="dash-head__actions">
          <Link v-if="createHref" :href="createHref" class="dash-btn dash-btn--primary">
            {{ t('dash-ad-new-request') }}
          </Link>
          <Link v-if="learnersHref" :href="learnersHref" class="dash-btn">{{ t('ui-manage-learners') }}</Link>
        </div>
      </header>

      <DashPanel v-if="missingCompany" :title="t('ui-no-company-linked')">
        <p class="company-missing">{{ t('dash-ad-missing-cause') }}</p>
        <p class="company-missing">{{ t('dash-ad-missing-action') }}</p>
      </DashPanel>

      <template v-else>
        <div class="dash-split">
          <DashPanel :title="t('dash-ad-follow-up')" :note="deadlineNote" flush>
            <template v-if="learnersHref" #actions>
              <Link :href="learnersHref">{{ t('dash-ad-all-learners') }}</Link>
            </template>

            <DashDeadlines v-if="deadlines.length" :items="deadlines" />
            <DashEmpty
              v-else-if="enrollments.total"
              :title="t('dash-ad-no-deadlines')"
              :text="t('dash-ad-no-deadlines-text')"
            />
            <DashEmpty v-else :title="t('dash-ad-no-training')" :text="t('dash-ad-no-training-text')" />
          </DashPanel>

          <div class="company-side">
            <CompanyTrainingStatus :enrollments="enrollments" />

            <DashPanel
              :title="t('dash-ad-renewals')"
              :note="renewals.length ? count('dash-ad-renewals-note', renewalsCount) : ''"
              flush
            >
              <ul v-if="renewals.length">
                <li v-for="item in renewals" :key="item.id" class="dash-queue__row company-renewal">
                  <DashClock :days="item.days_left" />
                  <div class="dash-queue__main">
                    <Link v-if="item.url" :href="item.url" class="dash-queue__title">{{ item.learner?.name || '-' }}</Link>
                    <span v-else class="dash-queue__title">{{ item.learner?.name || '-' }}</span>
                    <span>{{ item.course?.title || t('dash-course-unavailable') }}</span>
                    <span class="dash-queue__meta">
                      {{ t(item.days_left < 0 ? 'dash-ad-expired-on' : 'dash-ad-expires-on', { date: formatDate(item.expires_on) }) }}
                    </span>
                  </div>
                </li>
              </ul>
              <DashEmpty v-else :title="t('dash-ad-no-renewals')" :text="t('dash-ad-no-renewals-text')" />
            </DashPanel>
          </div>
        </div>

        <DashFigures :items="figures" :label="t('dash-ad-figures')" />

        <DashPanel
          :title="t('ui-training-requests')"
          :note="recentRequests.length ? count('dash-ad-awaiting', requests.pending ?? 0) : ''"
          flush
        >
          <template v-if="requestsHref && recentRequests.length" #actions>
            <Link :href="requestsHref">{{ t('dash-ad-all-requests') }}</Link>
          </template>

          <CompanyRequestsTable
            v-if="recentRequests.length"
            :requests="recentRequests"
            :label="t('ui-training-requests')"
          />
          <DashEmpty
            v-else
            :title="t('dash-ad-no-requests')"
            :text="t(createHref ? 'dash-ad-no-requests-text' : 'dash-ad-no-requests-readonly')"
          >
            <Link v-if="createHref" :href="createHref" class="dash-btn">{{ t('dash-ad-new-request') }}</Link>
          </DashEmpty>
        </DashPanel>

        <DashPanel :title="t('dash-ad-newest-learners')" flush>
          <ul v-if="recentLearners.length" class="company-learners">
            <li v-for="item in recentLearners" :key="item.id" class="dash-queue__row company-learner">
              <DashAvatar :name="item.name" :src="item.photo_url" />
              <div class="dash-queue__main">
                <Link v-if="item.url" :href="item.url" class="dash-queue__title">{{ item.name || '-' }}</Link>
                <span v-else class="dash-queue__title">{{ item.name || '-' }}</span>
                <span>{{ item.email }}</span>
                <span class="dash-queue__meta">{{ count('dash-ad-courses', item.enrollments_count ?? 0) }}</span>
                <DashStatus v-if="item.status && item.status !== 'active'" :status="item.status" />
              </div>
              <DashProgress
                v-if="item.enrollments_count"
                :value="item.average_progress"
                :label="t('dash-progress-of', { name: item.name || '-' })"
              />
            </li>
          </ul>
          <DashEmpty
            v-else
            :title="t('dash-ad-no-learners')"
            :text="t(learnersHref ? 'dash-ad-no-learners-text' : 'dash-ad-no-learners-readonly')"
          >
            <Link v-if="learnersHref" :href="learnersHref" class="dash-btn">{{ t('ui-manage-learners') }}</Link>
          </DashEmpty>
        </DashPanel>
      </template>
    </div>
  </Layout>
</template>

<style scoped lang="scss">
.company-identity { display: flex; gap: 14px; align-items: center; min-width: 0; }

.company-identity__line {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 14px;
  align-items: center;
  margin-top: 4px;

  p { margin: 0; }
  p::first-letter { text-transform: uppercase; }
}

.company-missing { max-width: 68ch; font-size: 0.9375rem; }
.dash .company-missing + .company-missing { margin-top: 8px; }

.company-side { display: grid; grid-template-rows: auto 1fr; gap: 20px; min-width: 0; }

.company-learners .company-learner { border-top: 0; border-bottom: 1px solid var(--dash-line); }
.company-learners { margin-bottom: -1px; }

@media (min-width: 1200px) {
  .company-learners { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

.company-renewal { grid-template-columns: 104px minmax(0, 1fr); }
.company-learner { grid-template-columns: 36px minmax(0, 1fr) minmax(96px, 140px); }

@media (max-width: 575.98px) {
  .company-side { gap: 14px; }
  .company-renewal { grid-template-columns: 92px minmax(0, 1fr); }
  .company-learner { grid-template-columns: 36px minmax(0, 1fr); }
}
</style>
