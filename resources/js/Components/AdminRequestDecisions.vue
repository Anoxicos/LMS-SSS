<script setup>
import { onMounted, onUnmounted, ref } from 'vue'

const props = defineProps({ userId: { type: Number, required: true } })
const storageKey = 'lms_request_decisions_' + props.userId
const items = ref([])
let cursor
let timer
let pending

async function check() {
  if (document.hidden || pending || items.value.length) return
  pending = new AbortController()
  try {
    const { data } = await window.axios.get(route('company-requests.decisions'), {
      params: { cursor: localStorage.getItem(storageKey) },
      signal: pending.signal,
    })
    cursor = data.cursor
    items.value = data.items
  } catch (error) {
    if (error.code !== 'ERR_CANCELED') console.warn('Request notification check failed', error.message)
  } finally {
    pending = null
  }
}

function dismiss() {
  localStorage.setItem(storageKey, cursor)
  items.value = []
  check()
}

onMounted(() => {
  check()
  timer = window.setInterval(check, 60000)
  document.addEventListener('visibilitychange', check)
})
onUnmounted(() => {
  pending?.abort()
  window.clearInterval(timer)
  document.removeEventListener('visibilitychange', check)
})
</script>

<template>
  <div class="position-fixed bottom-0 end-0 p-3 decision-popup" aria-live="polite">
    <section v-if="items.length" class="toast show">
      <div class="toast-header">
        <strong class="me-auto">{{ $t('ui-company-requests') }}</strong>
        <button type="button" class="btn-close" :aria-label="$t('ui-close')" @click="dismiss" />
      </div>
      <ul class="toast-body list-unstyled mb-0 overflow-auto">
        <li v-for="item in items" :key="item.id">
          {{ item.reference }} · {{ $t(item.status === 'approved' ? 't-approved' : 't-rejected') }}
        </li>
      </ul>
    </section>
  </div>
</template>

<style scoped>
.decision-popup { z-index: 1080; max-width: 100vw; pointer-events: none; }
.toast { pointer-events: auto; }
.toast-body { max-height: 45vh; }
</style>
