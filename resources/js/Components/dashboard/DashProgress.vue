<script setup>
import { computed } from 'vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  value: { type: [Number, String], default: 0 },
  label: { type: String, required: true },
})

const { toPercent } = useDashboard()
const percent = computed(() => toPercent(props.value))
</script>

<template>
  <div class="dash-progress">
    <div
      class="dash-progress__track"
      role="progressbar"
      :aria-label="label"
      :aria-valuenow="percent"
      aria-valuemin="0"
      aria-valuemax="100"
    >
      <span :style="{ width: `${percent}%` }"></span>
    </div>
    <span class="dash-progress__value" aria-hidden="true">{{ percent }}%</span>
  </div>
</template>
