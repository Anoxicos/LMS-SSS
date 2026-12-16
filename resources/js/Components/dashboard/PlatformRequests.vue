<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import DashPanel from './DashPanel.vue'
import DashClock from './DashClock.vue'
import DashEmpty from './DashEmpty.vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  requests: { type: Array, default: () => [] },
  individualRequests: { type: Array, default: () => [] },
  total: { type: Number, default: 0 },
  allUrl: { type: String, default: null },
  individualUrl: { type: String, default: null },
})

const { t, count } = useDashboard()

const isEmpty = computed(() => !props.requests.length && !props.individualRequests.length)
const reference = request => request.reference || `#${request.id}`
</script>

<template>
  <DashPanel :title="t('dash-sa-requests-title')" :note="total ? count('dash-sa-requests-note', total) : ''" flush>
    <template v-if="allUrl" #actions>
      <Link :href="allUrl">{{ t('dash-sa-all-requests') }}</Link>
    </template>

    <DashEmpty v-if="isEmpty" :title="t('dash-sa-requests-empty-title')" :text="t('dash-sa-requests-empty-text')" />

    <template v-else>
      <ul v-if="requests.length" class="dash-queue">
        <li v-for="request in requests" :key="request.id" class="dash-queue__row">
          <DashClock :days="request.waiting_days" mode="waiting" />
          <div class="dash-queue__main">
            <span class="dash-queue__title">{{ request.company?.name || t('dash-sa-company-unavailable') }}</span>
            <span class="dash-queue__text">
              {{ request.course?.title || t('dash-course-unavailable') }}, {{ count('dash-sa-learners-count', request.learners_count) }}
            </span>
            <span class="dash-queue__meta">
              {{ reference(request) }}<template v-if="request.requested_by">, {{ t('dash-sa-requested-by', { name: request.requested_by.name }) }}</template>
            </span>
          </div>
          <Link
            v-if="request.url"
            :href="request.url"
            class="dash-btn platform-requests__review"
            :aria-label="t('dash-sa-review-name', { reference: reference(request) })"
          >{{ t('dash-sa-review') }}</Link>
        </li>
      </ul>
      <p v-else class="platform-requests__none">{{ t('dash-sa-requests-none-company') }}</p>

      <template v-if="individualRequests.length">
        <div class="platform-requests__subhead">
          <h3>{{ t('t-individual-requests') }}</h3>
          <Link v-if="individualUrl" :href="individualUrl">{{ t('dash-sa-all-individual') }}</Link>
        </div>
        <ul class="dash-queue">
          <li v-for="request in individualRequests" :key="request.id" class="dash-queue__row">
            <DashClock :days="request.waiting_days" mode="waiting" />
            <div class="dash-queue__main">
              <span class="dash-queue__title">{{ request.learner?.name || t('dash-sa-learner-unavailable') }}</span>
              <span class="dash-queue__text">{{ count('dash-sa-courses-count', request.courses_count) }}</span>
              <span class="dash-queue__meta">{{ reference(request) }}</span>
            </div>
            <Link
              v-if="request.url"
              :href="request.url"
              class="dash-btn platform-requests__review"
              :aria-label="t('dash-sa-review-name', { reference: reference(request) })"
            >{{ t('dash-sa-review') }}</Link>
          </li>
        </ul>
      </template>
    </template>
  </DashPanel>
</template>

<style scoped lang="scss">
.platform-requests__review { justify-self: end; }
.platform-requests__none { padding: 16px 20px; font-size: 0.875rem; }

.platform-requests__subhead {
  display: flex;
  flex-wrap: wrap;
  gap: 0 16px;
  align-items: center;
  justify-content: space-between;
  padding: 0 20px;
  border-block: 1px solid var(--dash-line);
  font-size: 0.8125rem;

  h3 { padding: 12px 0; color: var(--dash-ink); font-size: 0.875rem; font-weight: 600; }
  a { display: inline-flex; align-items: center; min-height: 44px; font-weight: 600; }
}

@media (max-width: 575.98px) {
  .platform-requests__review { justify-self: start; }
  .platform-requests__none { padding: 14px; }
  .platform-requests__subhead { padding: 0 14px; }
}
</style>
