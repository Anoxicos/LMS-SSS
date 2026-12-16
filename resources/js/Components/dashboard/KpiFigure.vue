<script setup>
import { useDashboard } from '@/composables/useDashboard'

defineProps({
  label: { type: String, required: true },
  value: { type: String, default: '' },
  details: { type: Array, default: () => [] },
  reason: { type: String, default: '' },
})

const { t } = useDashboard()
</script>

<template>
  <div class="kpi-figure">
    <dt>{{ label }}</dt>
    <dd class="kpi-figure__value" :class="{ 'is-missing': !value }">{{ value || t('dash-kpi-no-data') }}</dd>
    <dd v-if="!value && reason">{{ reason }}</dd>
    <dd v-for="detail in value ? details : []" :key="detail">{{ detail }}</dd>
    <dd v-if="$slots.default" class="kpi-figure__change"><slot /></dd>
  </div>
</template>

<style scoped lang="scss">
.kpi-figure {
  display: flex;
  flex-direction: column;
  min-width: 0;
  padding: 14px 20px 16px;
  background: var(--dash-surface);
  font-size: 0.8125rem;
  overflow-wrap: anywhere;

  dt { color: var(--dash-ink); font-weight: 600; }
}

.kpi-figure__value {
  margin: 4px 0 2px;
  color: var(--dash-ink);
  font-size: 1.5rem;
  font-weight: 600;
  line-height: 1.25;

  &.is-missing { font-size: 1.125rem; }
}

// Pinned to the bottom so the changes line up across figures with more or fewer details.
.kpi-figure__change { margin-top: auto; padding-top: 10px; }

@media (max-width: 575.98px) {
  .kpi-figure { padding-inline: 14px; }
}
</style>
