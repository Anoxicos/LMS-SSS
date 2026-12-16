<script setup>
import i18n from '@/i18n'

const t = (...args) => i18n.global.t(...args)

import { computed, nextTick, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import PlanDetailTree from './PlanDetailTree.vue'

const props = defineProps({
  form: {
    type: Object,
    required: true,
  },
  courseId: {
    type: [Number, String],
    required: true,
  },
  bankQuestions: {
    type: Array,
    default: () => [],
  },
  routePrefix: {
    type: String,
    default: 'courses',
  },
  courseRouteKey: {
    type: [Number, String],
    default: null,
  },
})

const apiCourseKey = computed(() => props.courseRouteKey ?? props.courseId)

const detailForm = ref({
  name: '',
  own_questions: 0,
})

const editingDetail = ref(null)
const parentDetail = ref(null)
const nameInput = ref(null)
const questionSearchInput = ref(null)
const questionSearch = ref('')
const selectedQuestionIds = ref([])
const questionsChanged = ref(false)
const saving = ref(false)
const errors = ref({})

const availableQuestions = computed(() => props.bankQuestions.filter((question) => (
  question.plan_detail_id == null || question.plan_detail_id === editingDetail.value?.id
)))

const visibleQuestions = computed(() => {
  const search = questionSearch.value.trim().toLocaleLowerCase()
  return availableQuestions.value.filter((question) =>
    [question.question, question.bank_title, question.name_chapter].some((text) =>
      text?.toLocaleLowerCase().includes(search)
    )
  )
})

const sectionQuestions = (detail) => props.bankQuestions.filter((question) => (
  detail.uses_assigned_questions
    ? question.plan_detail_id === detail.id
    : question.plan_detail_id == null && question.name_chapter === detail.name
))

watch(() => detailForm.value.name, (name) => {
  if (editingDetail.value || questionsChanged.value) return
  selectedQuestionIds.value = name.trim()
    ? sectionQuestions({ name: name.trim() }).map((question) => question.id)
    : []
})

const questionPoolSize = computed(() => selectedQuestionIds.value.length)

const focusName = () => nextTick(() => nameInput.value?.focus())

const detailNameOptions = computed(() => {
  const names = new Set((props.form.chapters || []).map((chapter) => chapter.title))

  const addDetailNames = (details) => {
    for (const detail of details) {
      names.add(detail.name)
      addDetailNames(detail.children || [])
    }
  }

  addDetailNames(props.form.plan.details || [])
  return [...names].filter(Boolean)
})

const globalQuestions = computed(() => {
  return (props.form.plan.details || []).reduce((sum, detail) => {
    return sum + Number(detail.total_questions || 0)
  }, 0)
})

const resetDetailForm = () => {
  detailForm.value = {
    name: '',
    own_questions: 0,
  }

  editingDetail.value = null
  parentDetail.value = null
  questionSearch.value = ''
  selectedQuestionIds.value = []
  questionsChanged.value = false
  errors.value = {}
}

const startAddRoot = () => {
  if (saving.value) return
  resetDetailForm()
  focusName()
}

const startAddChild = (detail) => {
  if (saving.value) return
  resetDetailForm()
  parentDetail.value = detail
  focusName()
}

const startEditDetail = (detail, focusQuestions = false) => {
  if (saving.value) return
  resetDetailForm()
  editingDetail.value = detail

  detailForm.value = {
    name: detail.name || '',
    own_questions: Number(detail.own_questions || 0),
  }
  selectedQuestionIds.value = sectionQuestions(detail).map((question) => question.id)
  if (focusQuestions && availableQuestions.value.length) {
    nextTick(() => questionSearchInput.value?.focus())
  } else {
    focusName()
  }
}

const saveDetail = () => {
  if (saving.value) return
  const name = detailForm.value.name.trim()
  if (!name) {
    errors.value = { name: t('ui-plan-detail-name-is-required') }
    focusName()
    return
  }

  const detail = editingDetail.value
  const payload = {
    name,
    own_questions: detailForm.value.own_questions || 0,
  }
  if (!detail) payload.parent_id = parentDetail.value?.id ?? null
  const renamingLegacySection = detail && !detail.uses_assigned_questions && name !== detail.name
  if (questionsChanged.value || (renamingLegacySection && selectedQuestionIds.value.length)) {
    payload.question_ids = selectedQuestionIds.value
  }

  const action = detail ? 'update' : 'store'
  const parameters = detail ? [apiCourseKey.value, detail.id] : apiCourseKey.value
  saving.value = true
  errors.value = {}
  router.post(route(`${props.routePrefix}.plan.details.${action}`, parameters), payload, {
    preserveScroll: true,
    onError: (validationErrors) => {
      errors.value = validationErrors
      if (validationErrors.question_ids) {
        const availableIds = new Set(availableQuestions.value.map((question) => question.id))
        selectedQuestionIds.value = selectedQuestionIds.value.filter((id) => availableIds.has(id))
      }
    },
    onSuccess: resetDetailForm,
    onFinish: () => { saving.value = false },
  })
}

const deleteDetail = (detail) => {
  if (saving.value) return
  Swal.fire({
    icon: 'warning',
    title: t('ui-plan-delete-section', { name: detail.name }),
    text: t('ui-plan-delete-section-help'),
    showCancelButton: true,
    confirmButtonText: t('ui-yes-delete'),
    cancelButtonText: t('ui-cancel'),
  }).then((result) => {
    if (!result.isConfirmed) return

    router.delete(
      route(`${props.routePrefix}.plan.details.delete`, [
        apiCourseKey.value,
        detail.id,
      ]),
      {
        preserveScroll: true,
        preserveState: true,
        onSuccess: resetDetailForm,
      }
    )
  })
}
</script>

<template>
  <div class="builder-section">
    <div class="section-heading">
      <h5>{{ $t('ui-plan') }}</h5>
      <p>{{ $t('ui-plan-sections-help') }}</p>
    </div>

    <BRow class="g-3">
      <BCol lg="5">
        <div class="builder-side-form">
          <h6 class="mb-3">{{ $t('ui-plan-information') }}</h6>

          <div class="mb-3">
            <label class="form-label">{{ $t('ui-plan-name') }}</label>

            <input
              v-model="form.plan.name"
              type="text"
              class="form-control modern-input"
              :placeholder="$t('ui-example-default-plan')"
            />
          </div>

          <div class="publish-card mb-3">
            <div>
              <h6 class="mb-1">{{ $t('ui-plan-status') }}</h6>
              <p class="text-muted mb-0">
                {{ form.plan.is_active ? 'This plan is active.' : 'This plan is inactive.' }}
              </p>
            </div>

            <div class="form-check form-switch">
              <input
                v-model="form.plan.is_active"
                class="form-check-input"
                type="checkbox"
                id="planStatus"
              />

              <label class="form-check-label" for="planStatus">
                {{ form.plan.is_active ? $t('t-active') : $t('ui-inactive') }}
              </label>
            </div>
          </div>

          <div class="global-question-card mb-3">
            <div class="global-question-icon">
              <i class="ri-questionnaire-line"></i>
            </div>

            <div>
              <span>{{ $t('ui-plan-exam-questions') }}</span>
              <h3>{{ globalQuestions }}</h3>
            </div>
          </div>

          <hr />

          <form @submit.prevent="saveDetail">
            <fieldset :disabled="saving" class="border-0 p-0 m-0">
              <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="mb-0">
                  {{
                    editingDetail
                      ? $t('ui-plan-edit-section')
                      : parentDetail
                        ? $t('ui-plan-add-subsection')
                        : $t('ui-plan-add-section')
                  }}
                </h6>

                <BButton
                  v-if="editingDetail || parentDetail"
                  type="button"
                  size="sm"
                  variant="light"
                  @click="startAddRoot"
                >
                  {{ $t('ui-plan-add-section') }}
                </BButton>
              </div>

              <div v-if="parentDetail" class="alert alert-info py-2">
                {{ $t('ui-plan-under-section', { name: parentDetail.name }) }}
              </div>

              <div class="mb-3">
                <label for="plan-detail-name" class="form-label">
                  {{ $t('ui-name') }} <span class="text-danger">*</span>
                </label>

                <input
                  id="plan-detail-name"
                  ref="nameInput"
                  v-model="detailForm.name"
                  type="text"
                  required
                  maxlength="255"
                  :aria-invalid="errors.name ? true : undefined"
                  :aria-describedby="errors.name ? 'plan-detail-name-error' : undefined"
                  :list="detailNameOptions.length ? 'plan-detail-name-options' : undefined"
                  class="form-control modern-input"
                  :placeholder="$t('ui-example-chapter-1-sub-chapter-1-1')"
                />
                <datalist id="plan-detail-name-options">
                  <option v-for="name in detailNameOptions" :key="name" :value="name" />
                </datalist>
                <p v-if="errors.name" id="plan-detail-name-error" class="text-danger mt-1 mb-0" role="alert">{{ errors.name }}</p>
              </div>

              <div class="mb-3">
                <label for="plan-detail-own-questions" class="form-label">{{ $t('ui-own-questions') }}</label>

                <input
                  id="plan-detail-own-questions"
                  v-model="detailForm.own_questions"
                  type="number"
                  min="0"
                  aria-describedby="plan-detail-question-count-help"
                  class="form-control modern-input"
                />
                <div id="plan-detail-question-count-help" class="form-text">{{ $t('ui-plan-own-questions-help') }}</div>
                <p v-if="errors.own_questions" class="text-danger mt-1 mb-0" role="alert">{{ errors.own_questions }}</p>
              </div>

              <fieldset class="mb-3 border-0 p-0">
                <legend class="form-label float-none w-auto">{{ $t('ui-question-banks') }}</legend>
                <p v-if="!availableQuestions.length" class="form-text mb-0">
                  {{ $t(bankQuestions.length ? 'ui-plan-no-available-questions' : 'ui-plan-no-bank-questions') }}
                  <Link v-if="!bankQuestions.length" :href="route('banks.index')">{{ $t('ui-question-banks') }}</Link>
                </p>
                <template v-else>
                  <label for="plan-question-search" class="visually-hidden">{{ $t('ui-plan-search-bank') }}</label>
                  <input
                    id="plan-question-search"
                    ref="questionSearchInput"
                    v-model="questionSearch"
                    type="search"
                    class="form-control modern-input"
                    :placeholder="$t('ui-plan-search-bank')"
                  />
                  <p v-if="!visibleQuestions.length" class="form-text mb-0 mt-2">{{ $t('ui-plan-no-matching-questions') }}</p>
                  <div v-else class="overflow-auto border rounded mt-2" style="max-height: 16rem">
                    <label
                      v-for="question in visibleQuestions"
                      :key="question.id"
                      class="d-flex align-items-start gap-2 px-3 py-2 mb-0 border-bottom text-break"
                    >
                      <input
                        v-model="selectedQuestionIds"
                        type="checkbox"
                        class="form-check-input flex-shrink-0"
                        :value="question.id"
                        @change="questionsChanged = true"
                      />
                      <span>
                        {{ question.question }}
                        <small class="d-block text-muted">{{ question.bank_title }}</small>
                      </span>
                    </label>
                  </div>
                  <p class="form-text mb-0" aria-live="polite">{{ $t('ui-plan-questions-in-pool', { count: questionPoolSize }) }}</p>
                </template>
                <p v-if="Number(detailForm.own_questions) > questionPoolSize" class="form-text text-warning-emphasis mb-0" role="status">
                  {{ $t('ui-plan-question-shortage') }}
                </p>
                <p v-if="errors.question_ids" class="text-danger mt-1 mb-0" role="alert">{{ errors.question_ids }}</p>
              </fieldset>

              <BButton
                type="submit"
                variant="primary"
                class="w-100 builder-action-btn"
              >
                <i :class="editingDetail ? 'ri-save-line me-1' : 'ri-add-line me-1'"></i>
                {{ $t(saving ? 'ui-plan-saving' : editingDetail ? 'ui-save-changes' : parentDetail ? 'ui-plan-add-subsection' : 'ui-plan-add-section') }}
              </BButton>

              <BButton
                v-if="editingDetail || parentDetail"
                type="button"
                variant="light"
                class="w-100 builder-action-btn mt-2"
                @click="resetDetailForm"
              >
                {{ $t('ui-cancel') }}
              </BButton>
            </fieldset>
          </form>
        </div>
      </BCol>

      <BCol lg="7">
        <PlanDetailTree
          v-if="form.plan.details && form.plan.details.length"
          :details="form.plan.details"
          @add-child="startAddChild"
          @edit-detail="startEditDetail"
          @assign-questions="startEditDetail($event, true)"
          @delete-detail="deleteDetail"
        />

        <div v-else class="empty-box">
          <i class="ri-node-tree"></i>
          <h6>{{ $t('ui-plan-no-sections') }}</h6>
          <p>{{ $t('ui-plan-add-first-section') }}</p>
        </div>
      </BCol>
    </BRow>
  </div>
</template>
