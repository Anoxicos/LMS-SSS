<script setup>
import NavBar from '@/Components/nav-bar-anonyme.vue'
</script>

<template>
  <div class="learner-workspace">
    <NavBar in-flow />
    <main>
      <slot />
    </main>
  </div>
</template>

<style scoped>
.learner-workspace {
  --course-nav-height: 4rem;
  --course-gutter: clamp(0.75rem, 2vw, 2rem);
  --course-panel-radius: 0.875rem;
  min-block-size: 100dvh;
  color: var(--ink);
  background: var(--paper);
}

.learner-workspace :deep(:is(a, button, input, [tabindex]):focus-visible) {
  outline: 2px solid var(--signal);
  outline-offset: 3px;
}
</style>
