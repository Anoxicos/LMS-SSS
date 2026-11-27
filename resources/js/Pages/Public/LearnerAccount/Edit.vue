<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import { nextTick, ref } from 'vue'
import LearnerWorkspace from '@/Layouts/learner-workspace.vue'

defineOptions({
  layout: LearnerWorkspace,
})

const props = defineProps({
  learner: {
    type: Object,
    required: true,
  },
})

const form = useForm({
  first_name: props.learner.first_name || '',
  middle_name: props.learner.middle_name || '',
  last_name: props.learner.last_name || '',
  country: props.learner.country || '',
  date_of_birth: props.learner.date_of_birth || '',
  place_of_birth: props.learner.place_of_birth || '',
  passport_number: props.learner.passport_number || '',
  passport_file: null,
})

const nameFields = [
  { key: 'first_name', label: 't-first-name', autocomplete: 'given-name', required: true },
  { key: 'middle_name', label: 't-middle-name', autocomplete: 'additional-name' },
  { key: 'last_name', label: 't-last-name', autocomplete: 'family-name', required: true },
]

const identityFields = [
  { key: 'country', label: 't-country', autocomplete: 'country-name' },
  { key: 'date_of_birth', label: 't-date-of-birth', autocomplete: 'bday', type: 'date' },
  { key: 'place_of_birth', label: 't-place-of-birth' },
  { key: 'passport_number', label: 't-passport-number' },
].map(field => ({ ...field, required: true }))

const profileForm = ref(null)
const generalError = ref(null)
const passportInput = ref(null)
const passportDragging = ref(false)
const passportUploadError = ref(false)

const selectPassport = file => {
  form.clearErrors('passport_file')
  const extension = file?.name.split('.').pop()?.toLowerCase()
  passportUploadError.value = Boolean(
    file && (!['pdf', 'jpg', 'jpeg', 'png'].includes(extension) || file.size > 5 * 1024 * 1024)
  )
  form.passport_file = passportUploadError.value ? null : file
}

const handlePassportDrop = event => {
  passportDragging.value = false
  if (form.processing || !event.dataTransfer.files.length) return

  const files = new DataTransfer()
  files.items.add(event.dataTransfer.files[0])
  passportInput.value.files = files.files
  selectPassport(files.files[0])
}

const clearPassport = () => {
  passportInput.value.value = ''
  selectPassport(null)
  passportInput.value.focus()
}

const submit = () => {
  if (passportUploadError.value) {
    passportInput.value.focus()
    return
  }

  form.post(route('learner-account.update'), {
    forceFormData: true,
    preserveScroll: true,
    onError: async () => {
      await nextTick()
      const errorTarget = profileForm.value?.querySelector('[aria-invalid="true"]') || generalError.value
      errorTarget?.focus()
    },
  })
}
</script>

<template>
  <Head :title="$t('t-complete-learner-profile')" />

  <section class="profile-page" aria-labelledby="learner-profile-title">
    <header class="profile-intro">
      <h1 id="learner-profile-title">{{ $t('t-complete-your-learner-profile') }}</h1>
      <p>{{ $t('t-learner-profile-requirement') }}</p>
    </header>

    <form ref="profileForm" class="profile-form" :aria-busy="form.processing" @submit.prevent="submit">
      <div class="profile-fields">
        <section aria-labelledby="learner-account-title">
          <header class="account-heading">
            <h2 id="learner-account-title">{{ $t('t-account-information') }}</h2>
            <p>{{ learner.email }}</p>
          </header>

          <p v-if="form.errors.profile" ref="generalError" class="global-error" role="alert" tabindex="-1">
            {{ form.errors.profile }}
          </p>

          <div
            v-for="(fields, group) in [nameFields, identityFields]"
            :key="group"
            class="field-grid"
            :class="{ 'name-grid': group === 0 }"
          >
            <div v-for="field in fields" :key="field.key" class="profile-field">
              <label :for="field.key">
                {{ $t(field.label) }}
                <span v-if="!field.required" class="optional-label">({{ $t('t-optional') }})</span>
              </label>
              <input
                :id="field.key"
                v-model="form[field.key]"
                :name="field.key"
                :type="field.type || 'text'"
                :autocomplete="field.autocomplete"
                :maxlength="field.type ? undefined : 255"
                :required="field.required"
                :aria-invalid="Boolean(form.errors[field.key])"
                :aria-describedby="form.errors[field.key] ? field.key + '-error' : undefined"
                @input="form.clearErrors(field.key)"
              >
              <p v-if="form.errors[field.key]" :id="field.key + '-error'" class="field-error">
                {{ form.errors[field.key] }}
              </p>
            </div>
          </div>
        </section>

        <section class="profile-upload" aria-labelledby="passport-file-label">
          <h2><label id="passport-file-label" for="passport_file">{{ $t('t-passport-document') }}</label></h2>
          <p v-if="learner.has_passport_file" class="passport-replacement">
            {{ $t('t-passport-replacement-hint') }}
          </p>

          <div
            class="passport-picker"
            :class="{ 'is-dragging': passportDragging }"
            @dragenter.prevent="passportDragging = !form.processing"
            @dragover.prevent="passportDragging = !form.processing"
            @dragleave.prevent="passportDragging = false"
            @drop.prevent="handlePassportDrop"
          >
            <input
              id="passport_file"
              ref="passportInput"
              name="passport_file"
              type="file"
              accept=".pdf,.jpg,.jpeg,.png"
              :required="!learner.has_passport_file"
              :disabled="form.processing"
              :aria-invalid="Boolean(passportUploadError || form.errors.passport_file)"
              :aria-describedby="passportUploadError || form.errors.passport_file ? 'passport-format passport-error' : 'passport-format'"
              @change="selectPassport($event.target.files[0] || null)"
            >
            <button
              v-if="form.passport_file || passportUploadError"
              type="button"
              class="clear-passport"
              :disabled="form.processing"
              @click="clearPassport"
            >
              {{ $t('t-clear') }}
            </button>
          </div>

          <p id="passport-format" class="passport-format">{{ $t('t-passport-file-formats') }}</p>
          <p
            v-if="passportUploadError || form.errors.passport_file"
            id="passport-error"
            class="field-error"
            role="alert"
          >
            {{ passportUploadError ? $t('t-passport-file-invalid') : form.errors.passport_file }}
          </p>

          <div v-if="form.processing && form.progress" class="upload-progress">
            <progress
              :value="form.progress.percentage"
              max="100"
              :aria-label="$t('t-passport-document')"
            ></progress>
            <span aria-hidden="true">{{ form.progress.percentage }}%</span>
          </div>
        </section>
      </div>

      <footer class="profile-actions">
        <button type="submit" :disabled="form.processing">
          {{ form.processing ? $t('t-saving') : $t('t-save-and-continue-to-cart') }}
          <i v-if="!form.processing" class="ri-arrow-right-line" aria-hidden="true"></i>
        </button>
      </footer>
    </form>
  </section>
</template>

<style scoped>
.profile-page {
  max-inline-size: 58rem;
  margin-inline: auto;
  padding: clamp(1.5rem, 4vw, 3rem) var(--course-gutter) 3rem;
}

.profile-intro {
  margin-block-end: 1.5rem;
}

.profile-intro h1 {
  margin: 0 0 0.5rem;
  color: var(--ink);
  font-size: clamp(1.65rem, 1.25rem + 1.5vw, 2.5rem);
  font-weight: 700;
  line-height: 1.17;
  letter-spacing: -0.025em;
}

.profile-intro p {
  max-inline-size: 62ch;
  margin: 0;
  color: var(--slate);
  line-height: 1.55;
}

.profile-form {
  border: 1px solid var(--sand);
  border-radius: var(--course-panel-radius);
  background: var(--chalk);
}

.profile-fields,
.profile-actions {
  padding: clamp(1rem, 3vw, 1.75rem);
}

.account-heading {
  margin-block-end: 1.25rem;
}

.profile-form h2 {
  margin: 0;
  color: var(--ink);
  font-size: 1.125rem;
  font-weight: 700;
  line-height: 1.3;
}

.account-heading p,
.passport-replacement,
.passport-format {
  margin: 0.375rem 0 0;
  color: var(--slate);
  font-size: 0.875rem;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.field-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1rem;
}

.field-grid + .field-grid {
  margin-block-start: 1rem;
}

.name-grid {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.profile-field {
  min-inline-size: 0;
}

.profile-field label {
  display: block;
  margin-block-end: 0.375rem;
  color: var(--ink);
  font-size: 0.875rem;
  font-weight: 650;
}

.optional-label {
  color: var(--slate);
  font-weight: 400;
}

.profile-field input {
  inline-size: 100%;
  min-inline-size: 0;
  min-block-size: 2.875rem;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--slate);
  border-radius: 0.5rem;
  color: var(--ink);
  background: var(--chalk);
  font-size: 1rem;
}

.profile-field input[aria-invalid="true"] {
  border-color: var(--danger-deep);
}

.field-error,
.global-error {
  margin: 0.375rem 0 0;
  color: var(--danger-deep);
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}

.global-error {
  margin-block-end: 1rem;
  padding: 0.75rem;
  border: 1px solid var(--danger-deep);
  border-radius: 0.5rem;
}

.profile-upload {
  margin-block-start: 1.5rem;
  padding-block-start: 1.25rem;
  border-top: 1px solid var(--sand);
}

.passport-picker {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 0.75rem;
  margin-block-start: 0.75rem;
  padding: 0.5rem;
  border: 1px solid var(--slate);
  border-radius: 0.5rem;
  background: var(--paper);
}

.passport-picker:has(input[aria-invalid="true"]) {
  border-color: var(--danger-deep);
}

.passport-picker.is-dragging {
  outline: 2px dashed var(--signal);
  outline-offset: 2px;
}

.passport-picker input {
  flex: 1 1 13rem;
  inline-size: 100%;
  min-inline-size: 0;
  max-inline-size: 100%;
  color: var(--slate);
  font-size: 0.875rem;
  cursor: pointer;
}

.passport-picker input::file-selector-button,
.clear-passport,
.profile-actions button {
  min-block-size: 2.75rem;
  padding: 0.5rem 0.875rem;
  border-radius: 0.5rem;
  font-weight: 650;
  cursor: pointer;
}

.passport-picker input::file-selector-button {
  margin-inline-end: 0.625rem;
  border: 1px solid var(--slate);
  color: var(--ink);
  background: var(--chalk);
}

.passport-picker input:not(:disabled):hover::file-selector-button {
  background: var(--sand);
}

.clear-passport {
  border: 0;
  background: transparent;
  color: var(--signal-deep);
}

.clear-passport:hover:not(:disabled) {
  background: var(--chalk);
}

.upload-progress {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  margin-block-start: 0.75rem;
}

.upload-progress progress {
  flex: 1;
  block-size: 0.5rem;
  accent-color: var(--signal-deep);
}

.profile-actions {
  display: flex;
  justify-content: flex-end;
  padding-block: 1rem;
  border-top: 1px solid var(--sand);
}

.profile-actions button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  border: 0;
  color: var(--chalk);
  background: var(--signal-deep);
}

.profile-actions button:is(:hover, :active):not(:disabled) {
  background: var(--ink);
}

.profile-form :disabled,
.passport-picker input:disabled::file-selector-button {
  cursor: not-allowed;
}

.profile-actions button:disabled {
  background: var(--slate);
}

@media (max-width: 43.99rem) {
  .name-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .name-grid .profile-field:last-child {
    grid-column: 1 / -1;
  }
}

@media (max-width: 31.99rem) {
  .field-grid,
  .name-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .profile-actions button {
    inline-size: 100%;
  }
}
</style>
