<script setup>
defineProps({
  title: { type: String, required: true },
  text: { type: String, default: '' },
})
</script>

<template>
  <div class="dash-empty">
    <p class="dash-empty__title">{{ title }}</p>
    <p v-if="text">{{ text }}</p>
    <slot />
  </div>
</template>
