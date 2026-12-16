<script setup>
import { ref } from 'vue'

const props = defineProps({
  details: {
    type: Array,
    required: true,
  },
  level: {
    type: Number,
    default: 0,
  },
})

const emit = defineEmits([
  'add-child',
  'edit-detail',
  'assign-questions',
  'delete-detail',
])

const openedNodes = ref({})

const toggleNode = (detail) => {
  openedNodes.value[detail.id] = !isOpen(detail)
}

const isOpen = (detail) => {
  return openedNodes.value[detail.id] ?? true
}

const hasChildren = (detail) => {
  return detail.children && detail.children.length
}
</script>

<template>
  <div class="plan-tree">
    <div
      v-for="detail in details"
      :key="detail.id"
      class="plan-tree-node"
      :class="{ 'ms-2 ms-md-3': level > 0 }"
    >
      <div class="plan-tree-card flex-wrap">
        <div class="plan-tree-icon d-none d-sm-inline-flex" aria-hidden="true">
          <i :class="hasChildren(detail) ? 'ri-folder-3-line' : 'ri-file-list-3-line'"></i>
        </div>

        <div class="min-width-0 flex-grow-1">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <h6 class="mb-0 text-truncate">
              {{ detail.name }}
            </h6>

            <span class="mini-badge file">
              {{ $t('ui-plan-direct-count', { count: detail.own_questions || 0 }) }}
            </span>

            <span v-if="hasChildren(detail)" class="mini-badge success">
              {{ $t('ui-plan-total-count', { count: detail.total_questions || 0 }) }}
            </span>
          </div>

        </div>

        <div class="d-flex flex-wrap gap-2">
          <BButton
            v-if="hasChildren(detail)"
            type="button"
            size="sm"
            variant="soft-secondary"
            class="action-btn"
            :aria-expanded="isOpen(detail)"
            :aria-label="$t(isOpen(detail) ? 'ui-plan-hide-subsections' : 'ui-plan-show-subsections')"
            :title="$t(isOpen(detail) ? 'ui-plan-hide-subsections' : 'ui-plan-show-subsections')"
            @click="toggleNode(detail)"
          >
            <i :class="isOpen(detail) ? 'ri-arrow-up-s-line' : 'ri-arrow-down-s-line'"></i>
          </BButton>

          <BButton
            type="button"
            size="sm"
            variant="soft-secondary"
            @click="emit('add-child', detail)"
          >
            {{ $t('ui-plan-add-subsection') }}
          </BButton>

          <BButton
            type="button"
            size="sm"
            variant="soft-primary"
            @click="emit('assign-questions', detail)"
          >
            {{ $t('ui-plan-assign-questions') }}
          </BButton>

          <BButton
            type="button"
            size="sm"
            variant="soft-primary"
            class="action-btn"
            :aria-label="$t('ui-plan-edit-section')"
            :title="$t('ui-plan-edit-section')"
            @click="emit('edit-detail', detail)"
          >
            <i class="ri-pencil-line"></i>
          </BButton>

          <BButton
            type="button"
            size="sm"
            variant="soft-danger"
            class="action-btn"
            :aria-label="$t('ui-delete')"
            :title="$t('ui-delete')"
            @click="emit('delete-detail', detail)"
          >
            <i class="ri-delete-bin-6-line"></i>
          </BButton>
        </div>
      </div>

      <PlanDetailTree
        v-if="hasChildren(detail) && isOpen(detail)"
        :details="detail.children"
        :level="level + 1"
        @add-child="emit('add-child', $event)"
        @edit-detail="emit('edit-detail', $event)"
        @assign-questions="emit('assign-questions', $event)"
        @delete-detail="emit('delete-detail', $event)"
      />
    </div>
  </div>
</template>
