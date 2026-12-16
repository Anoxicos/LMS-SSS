<script setup>
import { useId } from './useId'

defineProps({
  title: { type: String, required: true },
  note: { type: String, default: '' },
  flush: { type: Boolean, default: false },
})

const headingId = useId('dash-panel')
</script>

<template>
  <section class="dash-panel" :aria-labelledby="headingId">
    <header class="dash-panel__head">
      <div class="dash-panel__heading">
        <h2 :id="headingId">{{ title }}</h2>
        <p v-if="note">{{ note }}</p>
      </div>
      <div v-if="$slots.actions" class="dash-panel__actions"><slot name="actions" /></div>
    </header>
    <div class="dash-panel__body" :class="{ 'is-flush': flush }"><slot /></div>
  </section>
</template>
