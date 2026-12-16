<script setup>
import { ref, watch } from 'vue'
import { useDashboard } from '@/composables/useDashboard'

const props = defineProps({
  name: { type: String, default: '' },
  src: { type: String, default: '' },
  logo: { type: Boolean, default: false },
})

const { initials } = useDashboard()
const failed = ref(false)

watch(() => props.src, () => { failed.value = false })
</script>

<template>
  <span class="dash-avatar" :class="{ 'is-logo': logo }" aria-hidden="true">
    <img v-if="src && !failed" :src="src" alt="" width="36" height="36" loading="lazy" @error="failed = true" />
    <template v-else>{{ initials(name) }}</template>
  </span>
</template>
