<script setup>
import { Link } from '@inertiajs/vue3'
import DashClock from './DashClock.vue'
import DashProgress from './DashProgress.vue'
import { useDashboard } from '@/composables/useDashboard'

defineProps({
  items: { type: Array, required: true },
  showCompany: { type: Boolean, default: false },
})

const { t, formatDate } = useDashboard()
</script>

<template>
  <ul class="dash-queue">
    <li v-for="item in items" :key="item.id" class="dash-queue__row">
      <DashClock :days="item.days_left" />
      <div class="dash-queue__main">
        <Link v-if="item.url" :href="item.url" class="dash-queue__title">{{ item.learner?.name || '-' }}</Link>
        <span v-else class="dash-queue__title">{{ item.learner?.name || '-' }}</span>
        <span class="dash-queue__text">{{ item.course?.title || t('dash-course-unavailable') }}</span>
        <span class="dash-queue__meta">
          <template v-if="showCompany && item.company">{{ item.company.name }}, </template>
          {{ t('dash-due-on', { date: formatDate(item.due_date) }) }}
        </span>
      </div>
      <DashProgress
        :value="item.progress_percent"
        :label="t('dash-progress-of', { name: item.learner?.name || '-' })"
      />
    </li>
  </ul>
</template>
