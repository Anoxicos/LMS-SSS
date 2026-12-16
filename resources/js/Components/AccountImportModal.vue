<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'

const props = defineProps({
  modelValue: Boolean,
  roles: Array,
  companies: Array,
  authUser: Object,
  learner: Boolean,
})
const emit = defineEmits(['update:modelValue'])
const form = useForm({ file: null, role: '', company_id: '' })
const isSuperAdmin = computed(() => props.authUser.role === 'Super-admin')
const rowsWithErrors = computed(() => Object.entries(form.errors)
  .filter(([field]) => field.startsWith('rows.')))
const resource = computed(() => props.learner ? 'learners' : 'users')
const titleKey = computed(() => props.learner ? 'ui-import-learners' : 'ui-import-users')
const importingKey = computed(() => props.learner ? 'ui-learner-importing' : 'ui-user-importing')

function close() {
  emit('update:modelValue', false)
}

function submit() {
  form.clearErrors()
  form.post(route(resource.value + '.import'), {
    preserveScroll: true,
    onSuccess: close,
  })
}
</script>

<template>
  <BModal
    :model-value="modelValue"
    :title="$t(titleKey)"
    :hide-header-close="form.processing"
    :no-close-on-esc="form.processing"
    no-close-on-backdrop
    hide-footer
    @update:model-value="emit('update:modelValue', $event)"
    @hidden="form.reset().clearErrors()"
  >
    <form v-if="modelValue" @submit.prevent="submit">
      <p class="text-break">{{ $t(learner ? 'ui-learner-import-file-help' : 'ui-user-import-file-help') }}</p>
      <a :href="route(resource + '.import.template')" class="import-template">
        {{ $t('ui-user-import-template') }}
      </a>

      <div class="mb-3">
        <label for="users-import-file" class="form-label">{{ $t('ui-user-import-file') }}</label>
        <input
          id="users-import-file"
          type="file"
          accept=".csv,.xls,.xlsx"
          class="form-control"
          :class="{ 'is-invalid': form.errors.file }"
          :aria-describedby="form.errors.file ? 'users-import-file-error' : undefined"
          :disabled="form.processing"
          required
          @change="form.file = $event.target.files[0] ?? null"
        >
        <div v-if="form.errors.file" id="users-import-file-error" class="invalid-feedback" role="alert">
          {{ form.errors.file }}
        </div>
      </div>

      <div v-if="isSuperAdmin" class="mb-3">
        <label for="users-import-company" class="form-label">{{ $t('ui-company') }}</label>
        <select
          id="users-import-company"
          v-model="form.company_id"
          class="form-select"
          :class="{ 'is-invalid': form.errors.company_id }"
          :aria-describedby="form.errors.company_id ? 'users-import-company-error' : undefined"
          :disabled="form.processing"
          required
        >
          <option value="" disabled>{{ $t('ui-user-import-select-company') }}</option>
          <option v-for="company in companies" :key="company.id" :value="company.id">{{ company.name }}</option>
        </select>
        <div v-if="form.errors.company_id" id="users-import-company-error" class="invalid-feedback" role="alert">
          {{ form.errors.company_id }}
        </div>
      </div>

      <div v-if="!learner" class="mb-3">
        <label for="users-import-role" class="form-label">{{ $t('ui-role') }}</label>
        <select
          id="users-import-role"
          v-model="form.role"
          class="form-select"
          :class="{ 'is-invalid': form.errors.role }"
          :aria-describedby="form.errors.role ? 'users-import-role-error' : undefined"
          :disabled="form.processing"
          required
        >
          <option value="" disabled>{{ $t('ui-user-import-select-role') }}</option>
          <option v-for="role in roles" :key="role.id" :value="role.name">{{ role.name }}</option>
        </select>
        <div v-if="form.errors.role" id="users-import-role-error" class="invalid-feedback" role="alert">
          {{ form.errors.role }}
        </div>
      </div>

      <p>{{ $t(learner ? 'ui-learner-import-password-help' : 'ui-user-import-password-help') }}</p>

      <div v-if="rowsWithErrors.length" class="alert alert-danger" role="alert">
        <p class="fw-semibold mb-2">{{ $t(learner ? 'ui-learner-import-row-errors' : 'ui-user-import-row-errors') }}</p>
        <ul class="mb-0 ps-3">
          <li v-for="[field, message] in rowsWithErrors" :key="field">{{ message }}</li>
        </ul>
      </div>

      <div class="d-flex flex-wrap justify-content-end gap-2">
        <BButton type="button" variant="light" :disabled="form.processing" @click="close">
          {{ $t('ui-cancel') }}
        </BButton>
        <BButton type="submit" variant="primary" :disabled="form.processing">
          {{ $t(form.processing ? importingKey : titleKey) }}
        </BButton>
      </div>
      <span v-if="form.processing" class="visually-hidden" role="status">{{ $t(importingKey) }}</span>
    </form>
  </BModal>
</template>

<style scoped>
.form-control,
.form-select,
.btn {
  min-height: 44px;
}

.import-template {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  margin-bottom: 0.5rem;
  text-decoration: underline;
}

.alert-danger {
  color: var(--danger-deep);
}
</style>
