<script setup>
import { Link } from '@inertiajs/vue3'
import { useDashboard } from '@/composables/useDashboard'

// items: [{ key, label, value, detail?, href?, suffix? }]
defineProps({
  items: { type: Array, required: true },
  label: { type: String, required: true },
})

const { formatNumber } = useDashboard()
</script>

<template>
  <dl class="dash-figures" :aria-label="label">
    <div v-for="item in items" :key="item.key" class="dash-figures__item">
      <dt>
        <Link v-if="item.href" :href="item.href">{{ item.label }}</Link>
        <template v-else>{{ item.label }}</template>
      </dt>
      <dd>
        <strong>{{ formatNumber(item.value) }}{{ item.suffix }}</strong>
        <span v-if="item.detail">{{ item.detail }}</span>
      </dd>
    </div>
  </dl>
</template>
