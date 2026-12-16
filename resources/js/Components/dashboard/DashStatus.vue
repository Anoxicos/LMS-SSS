<script setup>
import { useDashboard } from '@/composables/useDashboard'

defineProps({ status: { type: String, default: '' } })

const { statusLabel, statusTone } = useDashboard()
</script>

<template>
  <span class="dash-status" :class="`is-${statusTone(status)}`">{{ statusLabel(status) }}</span>
</template>
