<script setup>
import { computed } from 'vue'
import DashEmpty from './DashEmpty.vue'
import DashPanel from './DashPanel.vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  enrollments: { type: Object, required: true },
})

const { t, count, formatNumber, toPercent, share } = useDashboard()

const total = computed(() => Number(props.enrollments.total) || 0)

// Not the shared status labels: in French these have to agree with "inscriptions".
const LABELS = {
  not_started: 'dash-ad-state-not-started',
  in_progress: 'dash-ad-state-in-progress',
  completed: 'dash-ad-state-completed',
  expired: 'dash-ad-state-expired',
}

const states = computed(() => Object.keys(LABELS).map(key => {
  const value = Number(props.enrollments[key]) || 0
  const percent = share(value, total.value)

  return { key, value, label: t(LABELS[key]), percent: value && !percent ? '<1%' : `${percent}%` }
}))
</script>

<template>
  <DashPanel :title="t('dash-ad-training-status')" :note="total ? count('dash-ad-enrollments', total) : ''" :flush="!total">
    <template v-if="total">
      <!-- Hidden from assistive technology because the legend below carries the same figures as text. -->
      <div class="training-bar" aria-hidden="true">
        <span
          v-for="state in states.filter(item => item.value)"
          :key="state.key"
          :class="`is-${state.key}`"
          :style="{ flexGrow: state.value }"
        ></span>
      </div>

      <ul class="training-legend">
        <li v-for="state in states" :key="state.key">
          <span class="training-legend__mark" :class="`is-${state.key}`" aria-hidden="true"></span>
          <span>{{ state.label }}</span>
          <strong>{{ formatNumber(state.value) }}</strong>
          <span class="training-legend__percent">{{ state.percent }}</span>
        </li>
      </ul>

      <p class="training-average">
        <span>{{ t('ui-average-progress') }}</span>
        <strong>{{ toPercent(enrollments.average_progress) }}%</strong>
      </p>
    </template>

    <DashEmpty v-else :title="t('dash-ad-no-progress')" :text="t('dash-ad-no-training-status-text')" />
  </DashPanel>
</template>

<style scoped lang="scss">
// One hue, gaining contrast with the surface as training advances. Every step is at least 3:1 in both themes.
.is-not_started { background: color-mix(in srgb, var(--dash-accent) 72%, var(--dash-surface)); }
.is-in_progress { background: var(--dash-accent); }
.is-completed { background: color-mix(in srgb, var(--dash-accent) 50%, var(--dash-ink)); }
.is-expired { background: var(--dash-danger-mark); }

.training-bar {
  display: flex;
  gap: 2px;
  height: 16px;
  overflow: hidden;
  border-radius: 3px;

  span { flex: 0 1 0; min-width: 4px; }
}

.dash .training-legend {
  padding-top: 12px;
  font-size: 0.875rem;

  li {
    display: grid;
    grid-template-columns: 10px minmax(0, 1fr) auto 44px;
    gap: 10px;
    align-items: center;
    padding: 8px 0;
  }

  li + li { border-top: 1px solid var(--dash-line); }
}

.training-legend__mark { width: 10px; height: 10px; border-radius: 2px; }
.training-legend__percent { text-align: right; }

.training-legend strong,
.training-legend__percent,
.training-average strong { color: var(--dash-ink); font-variant-numeric: tabular-nums; }

.training-average {
  display: flex;
  gap: 12px;
  align-items: baseline;
  justify-content: space-between;
  padding-top: 12px;
  border-top: 1px solid var(--dash-line);
  font-size: 0.875rem;

  strong { font-size: 1.0625rem; }
}
</style>
