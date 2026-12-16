<script setup>

import { Head, Link, router } from '@inertiajs/vue3'

import { computed, onBeforeMount, onBeforeUnmount, onMounted, ref } from 'vue'

import LearnerWorkspace from '@/Layouts/learner-workspace.vue'
import i18n from '@/i18n'

const t = (...args) => i18n.global.t(...args)

import { useScormApi } from '@/composables/useScormApi'

import Swal from 'sweetalert2'

defineOptions({

  layout: LearnerWorkspace,

})

const props = defineProps({

  enrollment: {

    type: Object,

    required: true,

  },

})

const viewerShell = ref(null)

const isFullscreen = ref(false)
const isExpanded = ref(false)

const iframeLoaded = ref(false)

const course = computed(() => props.enrollment.course || {})

const enrollmentHashid = computed(() => props.enrollment.hashid || null)

const launchUrl = computed(() => course.value.scorm_launch_url || '')

const packageAvailable = computed(() => Boolean(launchUrl.value))

const attemptsRemaining = computed(() => Number(props.enrollment.attempts_rest || 0))

const trainingRequest = computed(() => props.enrollment.training_request || null)

const expiration = computed(() => props.enrollment.expiration || {})

const isExpired = computed(() => Boolean(

  props.enrollment.is_expired ||

  expiration.value?.is_expired

))

const formatTrainingDate = value => {

  if (!value) return '-'

  return new Date(`${value}T00:00:00`).toLocaleDateString(i18n.global.locale?.value === 'fr' ? 'fr-FR' : 'en-GB', {

    year: 'numeric',

    month: 'short',

    day: '2-digit',

  })

}

const trainingPeriodLabel = computed(() => {

  if (!trainingRequest.value) return '-'

  return `${formatTrainingDate(trainingRequest.value.start_date)} - ${formatTrainingDate(trainingRequest.value.end_date)}`

})

const scormCompleted = ref(Boolean(props.enrollment.course_completed))
const certificationCompleted = ref(Boolean(props.enrollment.certification_completed))
const usesFinalExam = computed(() => props.enrollment.assessment_type === 'final_exam')

/*
|--------------------------------------------------------------------------
| Real-time completion synchronization
|--------------------------------------------------------------------------
|
| A local 100% must be committed to Laravel before the learner navigates to
| courseFinish. This prevents the old situation where leaving and reopening
| the course was required before the final exam became available.
|
*/
const isLaravelExamReady = enrollment => {
  if (!enrollment) return false

  return Boolean(
    enrollment.course_completed === true &&
    enrollment.can_start_exam === true &&
    Number(enrollment.attempts_rest || 0) > 0 &&
    enrollment.is_expired !== true &&
    enrollment.training_request?.can_access_course !== false &&
    enrollment.training_request?.can_start_exam !== false
  )
}

/*
|--------------------------------------------------------------------------
| Laravel is the only authority that can unlock the exam
|--------------------------------------------------------------------------
|
| 100% in the browser is only a local visual state. The completion popup and
| the Final exam button stay locked until a fresh response from Laravel says
| BOTH course_completed=true and can_start_exam=true.
|
*/
const serverCompletionConfirmed = ref(
  isLaravelExamReady(props.enrollment)
)
const completionReachedThisSession = ref(false)
const completionSyncInProgress = ref(false)
const completionVerificationInProgress = ref(false)
const completionPopupOpened = ref(false)

let completionSyncRetryTimer = null
let completionSyncAttempts = 0


const courseFormatLabel = computed(() => {

  return course.value.scorm_version || 'SCORM'

})

const persistedCmiValues = {

  ...(props.enrollment.scorm_tracking?.cmi_data || {}),

}

const clampPercent = value => {

  const percent = Number(value)

  if (!Number.isFinite(percent)) {

    return 0

  }

  return Math.min(100, Math.max(0, percent))

}

const progressMeasureToPercent = value => {

  const measure = Number(value)

  if (!Number.isFinite(measure)) {

    return 0

  }

  return clampPercent(measure <= 1 ? measure * 100 : measure)

}

const resolveInitialCourseProgress = () => {

  if (scormCompleted.value) {

    return 100

  }

  const trackingMeasure = props.enrollment.scorm_tracking?.progress_measure

  if (

    trackingMeasure !== null &&

    trackingMeasure !== undefined &&

    trackingMeasure !== ''

  ) {

    return progressMeasureToPercent(trackingMeasure)

  }

  const enrollmentProgress = props.enrollment.progress_percent

  if (

    enrollmentProgress !== null &&

    enrollmentProgress !== undefined &&

    enrollmentProgress !== ''

  ) {

    return clampPercent(enrollmentProgress)

  }

  const savedMeasure = persistedCmiValues['cmi.progress_measure']

  if (

    savedMeasure !== null &&

    savedMeasure !== undefined &&

    savedMeasure !== ''

  ) {

    return progressMeasureToPercent(savedMeasure)

  }

  return 0

}

const courseProgress = ref(resolveInitialCourseProgress())

const resolveServerSyncedProgress = enrollment => {
  if (!enrollment) return 0

  const directProgress = Number(
    enrollment.scorm_progress_percent ??
    enrollment.progress_percent
  )

  if (Number.isFinite(directProgress)) {
    return clampPercent(directProgress)
  }

  const measure = enrollment.scorm_tracking?.progress_measure

  if (measure !== null && measure !== undefined && measure !== '') {
    return progressMeasureToPercent(measure)
  }

  return 0
}

/*
|--------------------------------------------------------------------------
| Last progress explicitly confirmed by Laravel
|--------------------------------------------------------------------------
|
| courseProgress is the live value shown in the viewer. This second value is
| intentionally server-only. Navigation is delayed when the browser is ahead
| of Laravel, so My Courses never opens with an older percentage.
|
*/
const lastServerSyncedProgress = ref(
  resolveServerSyncedProgress(props.enrollment)
)

/**

*|--------------------------------------------------------------------------

*| Monotonic progress during the current SCORM session

*|--------------------------------------------------------------------------

*|

*| Rapid navigation can generate several asynchronous Commit responses.

*| An older response may arrive after a newer real-time SetValue update.

*| Keep the highest value reached during this page session so the progress

*| bar never visually moves backwards from 60% to 51%, 52%, etc.

*|

**/

const highestSessionProgress = ref(

  clampPercent(courseProgress.value)

)

const applyCourseProgress = value => {

  const nextProgress = clampPercent(value)

  highestSessionProgress.value = Math.max(

    highestSessionProgress.value,

    nextProgress

  )

  courseProgress.value = highestSessionProgress.value

}

const formattedCourseProgress = computed(() => {

  return Math.round(clampPercent(courseProgress.value))

})

const hasUnsyncedProgress = computed(() => {
  return formattedCourseProgress.value >
    Math.round(clampPercent(lastServerSyncedProgress.value))
})

const isCourseProgressCompleted = computed(() => {

  return scormCompleted.value || formattedCourseProgress.value >= 100

})

/**

*|--------------------------------------------------------------------------

*| Final exam availability

*|--------------------------------------------------------------------------

*|

*| Do not depend on the initial training_request.can_start_exam prop here.

*| That value is produced before the SCORM package reaches 100% and therefore

*| stays stale until Laravel receives a fresh SCORM commit. The viewer may show

*| live progress immediately, but exam access is never unlocked locally. Laravel

*| must explicitly confirm course_completed and can_start_exam.

*|

**/

const canGoToExam = computed(() => {
  return !isExpired.value &&
    isCourseProgressCompleted.value &&
    serverCompletionConfirmed.value &&
    attemptsRemaining.value > 0 &&
    trainingRequest.value?.can_access_course !== false
})

const finalExamHelperText = computed(() => {
  if (isExpired.value) return t('ui-expired')
  if (attemptsRemaining.value <= 0) return t('t-no-attempts-remaining')

  if (
    isCourseProgressCompleted.value &&
    !serverCompletionConfirmed.value
  ) {
    return t('ui-saving-your-final-course-progress-before-the-exam-is-u')
  }

  if (canGoToExam.value) {
    return t('ui-your-course-completion-is-synchronized-you-can-now-acc')
  }

  return t('ui-complete-the-entire-scorm-course-to-unlock-the-final-e')
})

const progressStatusLabel = computed(() => {

  if (isCourseProgressCompleted.value) {

    return t('ui-completed')

  }

  if (formattedCourseProgress.value > 0) {

    return t('ui-in-progress')

  }

  return t('ui-not-started')

})

/**

*|--------------------------------------------------------------------------

*| Real-time SCORM progress

*|--------------------------------------------------------------------------

*|

*| The progress bar must not wait for the SCORM package to call Commit().

*| We listen directly to LMSSetValue / SetValue, update the interface

*| immediately, then trigger a debounced commit so Laravel is synchronized.

*|

**/

const runtimeCmiValues = ref({

  ...persistedCmiValues,

})

const runtimeCompletionReported = ref(false)

let realtimeHookRetryInterval = null

let realtimeCommitTimer = null
let realtimeServerSyncInterval = null
let progressNavigationUnsubscribe = null
let navigationSyncRetryTimer = null
let pendingNavigationUrl = null
let bypassNextNavigationGuard = false
let progressCommitInFlight = false
let progressCommitWatchdogTimer = null
let progressCommitQueuedWhileInFlight = false
let navigationSyncAttempts = 0

let completionCommitQueued = false

const completedScormStatuses = new Set([

  'completed',

  'passed',

])

const normalizeScormStatus = value => {

  return String(value || '').trim().toLowerCase()

}

const parseProgressCandidate = value => {

  if (value === null || value === undefined || value === '') {

    return null

  }

  if (typeof value === 'number') {

    return Number.isFinite(value)

      ? progressMeasureToPercent(value)

      : null

  }

  const normalized = String(value).trim()

  if (!normalized) return null

  const percentMatch = normalized.match(/^(-?\d+(?:\.\d+)?)\s*%$/)

  if (percentMatch) {

    return clampPercent(percentMatch[1])

  }

  const numericValue = Number(normalized)

  if (Number.isFinite(numericValue)) {

    return progressMeasureToPercent(numericValue)

  }

  return null

}

const findProgressInsideObject = (value, depth = 0) => {

  if (!value || typeof value !== 'object' || depth > 4) {

    return null

  }

  for (const [key, candidate] of Object.entries(value)) {

    if (/(progress|percent|percentage|completion)/i.test(key)) {

      const parsed = parseProgressCandidate(candidate)

      if (parsed !== null) {

        return parsed

      }

    }

  }

  for (const candidate of Object.values(value)) {

    const nested = findProgressInsideObject(candidate, depth + 1)

    if (nested !== null) {

      return nested

    }

  }

  return null

}

const progressFromSuspendData = value => {

  if (!value || typeof value !== 'string') {

    return null

  }

  try {

    return findProgressInsideObject(JSON.parse(value))

  } catch (error) {

    const match = value.match(

      /(?:progress|percent|percentage|completion)[^0-9]{0,12}(\d+(?:\.\d+)?)\s*%?/i

    )

    return match

      ? clampPercent(match[1])

      : null

  }

}

const progressFromLocation = value => {

  if (!value) return null

  const location = String(value)

  const fraction = location.match(

    /(?:^|\D)(\d+)\s*(?:\/|of)\s*(\d+)(?:\D|$)/i

  )

  if (!fraction) return null

  const current = Number(fraction[1])

  const total = Number(fraction[2])

  if (!Number.isFinite(current) || !Number.isFinite(total) || total <= 0) {

    return null

  }

  return clampPercent((current / total) * 100)

}

const resolveRealtimeProgress = values => {

  const progressMeasure =

    values['cmi.progress_measure'] ??

    values['cmi.core.progress_measure']

  const directProgress = parseProgressCandidate(progressMeasure)

  if (directProgress !== null) {

    return directProgress

  }

  const statuses = [

    values['cmi.core.lesson_status'],

    values['cmi.completion_status'],

    values['cmi.success_status'],

  ].map(normalizeScormStatus)

  if (statuses.some(status => completedScormStatuses.has(status))) {

    runtimeCompletionReported.value = true

    return 100

  }

  const suspendProgress = progressFromSuspendData(

    values['cmi.suspend_data']

  )

  if (suspendProgress !== null) {

    return suspendProgress

  }

  const locationProgress = progressFromLocation(

    values['cmi.location'] ??

    values['cmi.core.lesson_location']

  )

  if (locationProgress !== null) {

    return locationProgress

  }

  return null

}

const applyRuntimeCmiValue = (

  element,

  value,

  { requestCommit = false } = {}

) => {

  if (!element) return

  runtimeCmiValues.value = {

    ...runtimeCmiValues.value,

    [element]: value,

  }

  const progress = resolveRealtimeProgress(

    runtimeCmiValues.value

  )

  if (progress !== null) {

    /**

*     * Do not visually move backwards during the same SCORM session.

*     * A real course restart already clears the browser storage before launch.

*     */

    applyCourseProgress(progress)

    /**

*     * A SCORM package can report 100% before the asynchronous commit response

*     * updates the Inertia props. Unlock the exam immediately in the current

*     * page and force one final commit so Laravel receives the completed state.

*     */

    if (progress >= 100 || runtimeCompletionReported.value) {
      runtimeCompletionReported.value = true
      scormCompleted.value = true
      applyCourseProgress(100)

      if (!serverCompletionConfirmed.value) {
        completionReachedThisSession.value = true
        completionSyncInProgress.value = true
        queueCompletionCommit()
      }
    }

  }

  if (requestCommit && !runtimeCompletionReported.value) {

    scheduleRealtimeCommit()

  }

}

const getScormRuntimeApi = () => {

  if (typeof window === 'undefined') {

    return null

  }

  if (window.API_1484_11) {

    return {

      object: window.API_1484_11,

      setMethod: 'SetValue',

      getMethod: 'GetValue',

      commitMethod: 'Commit',

    }

  }

  if (window.API) {

    return {

      object: window.API,

      setMethod: 'LMSSetValue',

      getMethod: 'LMSGetValue',

      commitMethod: 'LMSCommit',

    }

  }

  return null

}

const commitRuntimeValues = () => {
  const runtimeApi = getScormRuntimeApi()

  if (!runtimeApi) return false

  const commit = runtimeApi.object?.[runtimeApi.commitMethod]

  if (typeof commit !== 'function') return false

  try {
    commit.call(runtimeApi.object, '')
    return true
  } catch (error) {
    console.warn('Unable to commit real-time SCORM progress:', error)
    return false
  }
}

const clearProgressCommitWatchdog = () => {
  if (!progressCommitWatchdogTimer) return

  window.clearTimeout(progressCommitWatchdogTimer)
  progressCommitWatchdogTimer = null
}

const startTrackedProgressCommit = () => {
  if (progressCommitInFlight) {
    progressCommitQueuedWhileInFlight = true
    return false
  }

  const started = commitRuntimeValues()

  if (!started) {
    return false
  }

  progressCommitInFlight = true
  clearProgressCommitWatchdog()

  /*
   * LMSCommit/Commit returns before the HTTP request inside useScormApi has
   * necessarily finished. If the request fails silently, do not leave the
   * viewer permanently stuck in an "in flight" state.
   */
  progressCommitWatchdogTimer = window.setTimeout(() => {
    progressCommitWatchdogTimer = null
    progressCommitInFlight = false

    if (hasUnsyncedProgress.value) {
      scheduleRealtimeCommit()
    }
  }, 4000)

  return true
}

const clearNavigationSyncRetry = () => {
  if (!navigationSyncRetryTimer) return

  window.clearTimeout(navigationSyncRetryTimer)
  navigationSyncRetryTimer = null
}

const clearCompletionSyncRetry = () => {
  if (!completionSyncRetryTimer) return

  window.clearTimeout(completionSyncRetryTimer)
  completionSyncRetryTimer = null
}

const scheduleCompletionSyncRetry = () => {
  clearCompletionSyncRetry()

  if (serverCompletionConfirmed.value) return
  if (!isCourseProgressCompleted.value) return
  if (completionSyncAttempts >= 10) {
    completionSyncInProgress.value = false
    return
  }

  completionSyncRetryTimer = window.setTimeout(() => {
    completionSyncRetryTimer = null
    requestCompletionSync()
  }, 1000)
}

const applyLaravelEnrollmentState = freshEnrollment => {
  if (!freshEnrollment) return false

  const freshProgress = Number(
    freshEnrollment.scorm_progress_percent ??
    freshEnrollment.progress_percent
  )

  if (Number.isFinite(freshProgress)) {
    const normalizedFreshProgress = clampPercent(freshProgress)
    lastServerSyncedProgress.value = Math.max(
      lastServerSyncedProgress.value,
      normalizedFreshProgress
    )
    applyCourseProgress(normalizedFreshProgress)
  }

  if (freshEnrollment.course_completed === true) {
    scormCompleted.value = true
    runtimeCompletionReported.value = true
    applyCourseProgress(100)
  }

  const ready = isLaravelExamReady(freshEnrollment)
  serverCompletionConfirmed.value = ready

  if (ready) {
    completionSyncInProgress.value = false
    completionSyncAttempts = 0
    clearCompletionSyncRetry()

    window.setTimeout(() => {
      showCourseCompletedPopup()
    }, 120)
  }

  return ready
}

const verifyCompletionWithLaravel = () => {
  if (!usesFinalExam.value) return
  if (serverCompletionConfirmed.value) return
  if (!isCourseProgressCompleted.value) return
  if (completionVerificationInProgress.value) return

  completionVerificationInProgress.value = true
  completionSyncInProgress.value = true
  armNavigationGuardBypass()

  router.reload({
    only: ['enrollment'],
    preserveScroll: true,
    preserveState: true,
    onSuccess: page => {
      const freshEnrollment = page?.props?.enrollment || null
      const ready = applyLaravelEnrollmentState(freshEnrollment)

      if (!ready) {
        scheduleCompletionSyncRetry()
      }
    },
    onError: () => {
      scheduleCompletionSyncRetry()
    },
    onFinish: () => {
      completionVerificationInProgress.value = false
    },
  })
}

function requestCompletionSync() {
  if (serverCompletionConfirmed.value) {
    completionSyncInProgress.value = false
    clearCompletionSyncRetry()
    return
  }

  if (!isCourseProgressCompleted.value) return

  completionSyncInProgress.value = true
  completionSyncAttempts += 1

  const commitStarted = startTrackedProgressCommit()

  if (!commitStarted && !progressCommitInFlight) {
    verifyCompletionWithLaravel()
    scheduleCompletionSyncRetry()
    return
  }

  /*
   * The SCORM Commit starts an asynchronous HTTP request. A successful Commit
   * alone is NOT enough to unlock the learner. We always ask Laravel again for
   * the fresh enrollment state before showing the completion popup.
   */
  window.setTimeout(() => {
    verifyCompletionWithLaravel()
  }, 350)

  scheduleCompletionSyncRetry()
}

function queueCompletionCommit() {
  if (completionCommitQueued || serverCompletionConfirmed.value) return

  completionCommitQueued = true

  if (realtimeCommitTimer) {
    window.clearTimeout(realtimeCommitTimer)
  }

  realtimeCommitTimer = window.setTimeout(() => {
    completionCommitQueued = false
    realtimeCommitTimer = null
    requestCompletionSync()
  }, 0)
}

function scheduleRealtimeCommit() {
  /*
   * Do not restart the timer on every SetValue. Some SCORM packages emit CMI
   * values continuously; the old debounce could therefore postpone Commit
   * forever. The first change now guarantees a server commit within 300 ms.
   */
  if (progressCommitInFlight) {
    progressCommitQueuedWhileInFlight = true
    return
  }

  if (realtimeCommitTimer) return

  realtimeCommitTimer = window.setTimeout(() => {
    realtimeCommitTimer = null

    const started = startTrackedProgressCommit()

    if (!started && !progressCommitInFlight) {
      window.setTimeout(() => {
        scheduleRealtimeCommit()
      }, 500)
    }
  }, 300)
}

const refreshServerProgress = () => {
  if (!hasUnsyncedProgress.value) return
  if (completionVerificationInProgress.value) return
  if (pendingNavigationUrl) return

  completionVerificationInProgress.value = true
  armNavigationGuardBypass()

  router.reload({
    only: ['enrollment'],
    preserveScroll: true,
    preserveState: true,
    onSuccess: page => {
      const freshEnrollment = page?.props?.enrollment || null

      if (freshEnrollment) {
        const freshProgress = resolveServerSyncedProgress(freshEnrollment)

        lastServerSyncedProgress.value = Math.max(
          lastServerSyncedProgress.value,
          freshProgress
        )

        applyLaravelEnrollmentState(freshEnrollment)
      }
    },
    onFinish: () => {
      completionVerificationInProgress.value = false
    },
  })
}

const startRealtimeServerSync = () => {
  if (realtimeServerSyncInterval) return

  realtimeServerSyncInterval = window.setInterval(() => {
    if (!hasUnsyncedProgress.value) return

    scheduleRealtimeCommit()

    /*
     * Do a lightweight partial Inertia reload as a second confirmation path.
     * This covers commit endpoints that return only { success: true } without
     * returning the synchronized percentage in their JSON response.
     */
    window.setTimeout(() => {
      refreshServerProgress()
    }, 500)
  }, 1500)
}

const stopRealtimeServerSync = () => {
  if (!realtimeServerSyncInterval) return

  window.clearInterval(realtimeServerSyncInterval)
  realtimeServerSyncInterval = null
}

const wrapScormSetValue = runtimeApi => {

  const apiObject = runtimeApi?.object

  const methodName = runtimeApi?.setMethod

  if (!apiObject || !methodName) return false

  if (apiObject.__lmsRealtimeProgressWrapped) return true

  const originalSetValue = apiObject[methodName]

  if (typeof originalSetValue !== 'function') return false

  try {

    apiObject[methodName] = function realtimeSetValue(element, value) {

      const result = originalSetValue.call(

        apiObject,

        element,

        value

      )

      applyRuntimeCmiValue(element, value, {

        requestCommit: true,

      })

      return result

    }

    Object.defineProperty(

      apiObject,

      '__lmsRealtimeProgressWrapped',

      {

        value: true,

        configurable: true,

      }

    )

    return true

  } catch (error) {

    console.warn('Unable to install real-time SCORM listener:', error)

    return false

  }

}

const installRealtimeScormListener = () => {

  return wrapScormSetValue(

    getScormRuntimeApi()

  )

}

const startRealtimeScormTracking = () => {

  if (installRealtimeScormListener()) {

    return

  }

  realtimeHookRetryInterval = window.setInterval(() => {

    if (installRealtimeScormListener()) {

      window.clearInterval(realtimeHookRetryInterval)

      realtimeHookRetryInterval = null

    }

  }, 300)

}

const stopRealtimeScormTracking = () => {

  if (realtimeCommitTimer) {

    window.clearTimeout(realtimeCommitTimer)

    realtimeCommitTimer = null

  }

  clearCompletionSyncRetry()



  if (realtimeHookRetryInterval) {

    window.clearInterval(realtimeHookRetryInterval)

    realtimeHookRetryInterval = null

  }

}

const getCommittedProgressPercent = response => {
  const percentValue =
    response?.progress_percent ??
    response?.enrollment?.progress_percent ??
    response?.scorm_tracking?.progress_percent

  if (percentValue !== null && percentValue !== undefined) {
    return clampPercent(percentValue)
  }

  const measureValue =
    response?.progress_measure ??
    response?.scorm_tracking?.progress_measure ??
    response?.cmi_data?.['cmi.progress_measure'] ??
    response?.scorm_tracking?.cmi_data?.['cmi.progress_measure']

  if (measureValue !== null && measureValue !== undefined) {
    return progressMeasureToPercent(measureValue)
  }

  const committedCmiData = {
    ...(response?.scorm_tracking?.cmi_data || {}),
    ...(response?.cmi_data || {}),
  }

  const committedLocation =
    response?.lesson_location ??
    response?.scorm_tracking?.lesson_location

  const committedSuspendData =
    response?.suspend_data ??
    response?.scorm_tracking?.suspend_data

  if (committedLocation !== null && committedLocation !== undefined) {
    committedCmiData['cmi.location'] = committedLocation
    committedCmiData['cmi.core.lesson_location'] = committedLocation
  }

  if (committedSuspendData !== null && committedSuspendData !== undefined) {
    committedCmiData['cmi.suspend_data'] = committedSuspendData
  }

  return resolveRealtimeProgress(committedCmiData)
}

const responseConfirmsExamReady = response => {
  const completed = (
    response?.course_completed === true ||
    response?.enrollment?.course_completed === true
  )

  const canStartExam = (
    response?.can_start_exam === true ||
    response?.enrollment?.can_start_exam === true
  )

  return completed && canStartExam
}

const showCourseCompletedPopup = async () => {
  if (!completionReachedThisSession.value) return
  if (!serverCompletionConfirmed.value) return
  if (completionPopupOpened.value) return
  if (isExpired.value) return
  if (attemptsRemaining.value <= 0) return
  if (trainingRequest.value?.can_access_course === false) return

  completionPopupOpened.value = true

  const result = await Swal.fire({
    icon: 'success',
    title: t('ui-course-completed'),
    html: `
      <div style="text-align:center;color:#475569;line-height:1.65;">
        <p style="margin:0 0 8px;">
          Congratulations! You have successfully completed
          <strong style="color:#071126;">${course.value.title || 'this course'}</strong>.
        </p>
        <p style="margin:0;">
          Your progress is synchronized at <strong style="color:#087f6f;">100%</strong>.
          You can now continue to the final exam.
        </p>
      </div>
    `,
    showCancelButton: true,
    confirmButtonText: t('ui-go-to-final-exam'),
    cancelButtonText: t('ui-stay-on-course'),
    confirmButtonColor: '#071126',
    cancelButtonColor: '#64748b',
    reverseButtons: true,
    allowOutsideClick: false,
    allowEscapeKey: true,
    focusConfirm: true,
  })

  if (result.isConfirmed) {
    goToFinalExam()
  }
}

const updateCourseProgressFromCommit = response => {
  progressCommitInFlight = false
  clearProgressCommitWatchdog()

  const committedProgress = getCommittedProgressPercent(response)

  if (committedProgress !== null) {
    const normalizedCommittedProgress = clampPercent(committedProgress)

    /*
     * Only values explicitly returned by Laravel may advance the server
     * watermark. Never copy the browser percentage into this value.
     */
    lastServerSyncedProgress.value = Math.max(
      lastServerSyncedProgress.value,
      normalizedCommittedProgress
    )

    applyCourseProgress(normalizedCommittedProgress)
  }

  if (progressCommitQueuedWhileInFlight) {
    progressCommitQueuedWhileInFlight = false
    scheduleRealtimeCommit()
  }

  /*
   * Never unlock from local 100% and never unlock from progress_percent=100
   * alone. The learner is ready only when Laravel explicitly confirms the
   * course completion AND the right to start the exam.
   */
  if (response?.certification_completed) certificationCompleted.value = true

  if (responseConfirmsExamReady(response)) {
    scormCompleted.value = true
    runtimeCompletionReported.value = true
    applyCourseProgress(100)

    serverCompletionConfirmed.value = true
    completionSyncInProgress.value = false
    completionSyncAttempts = 0
    clearCompletionSyncRetry()

    window.setTimeout(() => {
      showCourseCompletedPopup()
    }, 120)

    return
  }

  if (isCourseProgressCompleted.value) {
    completionReachedThisSession.value = true
    completionSyncInProgress.value = true
    verifyCompletionWithLaravel()
  }
}

const hasPreviousScormSession = Boolean(

  props.enrollment.scorm_tracking?.exists ||

  persistedCmiValues['cmi.core.lesson_location'] ||

  persistedCmiValues['cmi.location'] ||

  persistedCmiValues['cmi.suspend_data']

)

const initialCmiValues = {

  // Default statuses are used only when no saved value exists.

  'cmi.core.lesson_status': 'not attempted',

  'cmi.completion_status': 'unknown',

  'cmi.success_status': 'unknown',

  // Restore lesson_location, suspend_data, scores, interactions and statuses.

  ...persistedCmiValues,

  // These values belong to the LMS environment and must always override any

  // old value saved in cmi_data.

  'cmi.core.student_id': String(

    props.enrollment.learner?.id || props.enrollment.user_id || ''

  ),

  'cmi.core.student_name':

    props.enrollment.learner?.name || 'Learner',

  'cmi.core.entry': hasPreviousScormSession

    ? 'resume'

    : 'ab-initio',

  'cmi.core.lesson_mode': 'normal',

  'cmi.core.credit': 'credit',

  'cmi.learner_id': String(

    props.enrollment.learner?.id || props.enrollment.user_id || ''

  ),

  'cmi.learner_name':

    props.enrollment.learner?.name || 'Learner',

  'cmi.entry': hasPreviousScormSession

    ? 'resume'

    : 'ab-initio',

  'cmi.mode': 'normal',

  'cmi.credit': 'credit',

}

const scormStorageKey = computed(() => {

  return [

    'lms',

    'scorm',

    String(props.enrollment.user_id || 'user'),

    String(enrollmentHashid.value || 'enrollment'),

    String(course.value.id || 'course'),

  ].join(':')

})

/**

*|--------------------------------------------------------------------------

*| Remove the old browser progress before the learner retakes the course

*|--------------------------------------------------------------------------

*|

*| Laravel deletes scorm_trackings when only the final exam attempt remains.

*| The composable also keeps a synchronous browser copy so page refreshes can

*| resume safely. That local copy must be deleted before useScormApi reads it.

*|

**/

const clearScormRestartStorage = () => {

  if (!Boolean(props.enrollment.force_scorm_restart)) {

    return

  }

  const exactKey = scormStorageKey.value

  try {

    window.localStorage.removeItem(exactKey)

  } catch (error) {

    console.warn('Unable to clear local SCORM progress:', error)

  }

  try {

    window.sessionStorage.removeItem(exactKey)

  } catch (error) {

    console.warn('Unable to clear session SCORM progress:', error)

  }

}

clearScormRestartStorage()

const {

  apiReady,

  install: installScormApi,

  uninstall: uninstallScormApi,

} = useScormApi({

  version: course.value.scorm_version || '1.2',

  initialValues: initialCmiValues,

  commitUrl: route(

    'learner-space.scorm.commit',

    enrollmentHashid.value

  ),

  storageKey: scormStorageKey.value,

  onCommitSuccess: response => {

    updateCourseProgressFromCommit(response)

  },

})

const readFreshLaravelProgress = freshEnrollment => {
  return resolveServerSyncedProgress(freshEnrollment)
}

const armNavigationGuardBypass = () => {
  bypassNextNavigationGuard = true

  /*
   * Inertia dispatches the before event synchronously. The zero-delay fallback
   * prevents a stale bypass flag from allowing a later user navigation.
   */
  window.setTimeout(() => {
    bypassNextNavigationGuard = false
  }, 0)
}

const releasePendingNavigation = () => {
  if (!pendingNavigationUrl) return

  const destination = pendingNavigationUrl
  pendingNavigationUrl = null
  navigationSyncAttempts = 0
  clearNavigationSyncRetry()

  armNavigationGuardBypass()
  router.visit(destination)
}

const scheduleNavigationSyncRetry = () => {
  clearNavigationSyncRetry()

  if (!pendingNavigationUrl) return

  if (navigationSyncAttempts >= 8) {
    navigationSyncAttempts = 0
  }

  navigationSyncRetryTimer = window.setTimeout(() => {
    navigationSyncRetryTimer = null
    synchronizeBeforeNavigation()
  }, 450)
}

const verifyNavigationProgressWithLaravel = () => {
  if (!pendingNavigationUrl) return
  if (completionVerificationInProgress.value) {
    scheduleNavigationSyncRetry()
    return
  }

  completionVerificationInProgress.value = true
  armNavigationGuardBypass()

  router.reload({
    only: ['enrollment'],
    preserveScroll: true,
    preserveState: true,
    onSuccess: page => {
      const freshEnrollment = page?.props?.enrollment || null
      const freshProgress = readFreshLaravelProgress(freshEnrollment)

      lastServerSyncedProgress.value = Math.max(
        lastServerSyncedProgress.value,
        freshProgress
      )

      applyLaravelEnrollmentState(freshEnrollment)

      const browserPercent = formattedCourseProgress.value
      const laravelPercent = Math.round(freshProgress)

      if (laravelPercent >= browserPercent) {
        window.setTimeout(() => {
          releasePendingNavigation()
        }, 0)
        return
      }

      scheduleNavigationSyncRetry()
    },
    onError: () => {
      scheduleNavigationSyncRetry()
    },
    onFinish: () => {
      completionVerificationInProgress.value = false
    },
  })
}

function synchronizeBeforeNavigation() {
  if (!pendingNavigationUrl) return

  navigationSyncAttempts += 1

  const started = startTrackedProgressCommit()

  if (!started && !progressCommitInFlight) {
    scheduleNavigationSyncRetry()
    return
  }

  window.setTimeout(() => {
    verifyNavigationProgressWithLaravel()
  }, 300)
}

const installProgressNavigationGuard = () => {
  if (progressNavigationUnsubscribe) return

  progressNavigationUnsubscribe = router.on('before', event => {
    if (bypassNextNavigationGuard) {
      bypassNextNavigationGuard = false
      return
    }

    if (!hasUnsyncedProgress.value) return

    const visit = event?.detail?.visit
    const method = String(visit?.method || 'get').toLowerCase()

    if (method !== 'get') return

    const rawUrl = visit?.url
    if (!rawUrl) return

    if (typeof event?.preventDefault === 'function') {
      event.preventDefault()
    }

    pendingNavigationUrl = typeof rawUrl === 'string'
      ? rawUrl
      : rawUrl.toString()

    synchronizeBeforeNavigation()

    return false
  })
}

const uninstallProgressNavigationGuard = () => {
  if (typeof progressNavigationUnsubscribe === 'function') {
    progressNavigationUnsubscribe()
  }

  progressNavigationUnsubscribe = null
}

const handleVisibilityChange = () => {
  if (document.visibilityState !== 'hidden') return
  if (!hasUnsyncedProgress.value) return

  startTrackedProgressCommit()
}

const handlePageHide = () => {
  if (!hasUnsyncedProgress.value) return

  startTrackedProgressCommit()
}

const goBackToCourses = () => {

  router.visit(route('learner-space.my-courses'))

}

const goToFinalExam = () => {
  if (!enrollmentHashid.value) return

  if (!canGoToExam.value) {
    if (
      isCourseProgressCompleted.value &&
      !serverCompletionConfirmed.value
    ) {
      completionReachedThisSession.value = true
      requestCompletionSync()
    }

    return
  }

  router.visit(
    route('learner-space.course-finish', enrollmentHashid.value)
  )
}

const toggleFullscreen = async () => {
  if (isExpanded.value) {
    isExpanded.value = false
  } else if (isFullscreen.value) {
    await document.exitFullscreen()
  } else if (document.fullscreenEnabled && viewerShell.value?.requestFullscreen) {
    try {
      await viewerShell.value.requestFullscreen()
    } catch {
      expandPlayer()
    }
  } else {
    expandPlayer()
  }
}

const expandPlayer = () => {
  isExpanded.value = true
  viewerShell.value?.querySelector('.fullscreen-button')?.focus()
}

const handleExpandedEscape = event => {
  if (event.key === 'Escape' && isExpanded.value) {
    isExpanded.value = false
    viewerShell.value?.querySelector('.fullscreen-button')?.focus()
  }
}

const keepExpandedFocus = event => {
  if (isExpanded.value && !viewerShell.value?.contains(event.target)) {
    viewerShell.value?.querySelector('.fullscreen-button')?.focus()
  }
}

const handleFullscreenChange = () => {
  isFullscreen.value = document.fullscreenElement === viewerShell.value
}

const handleIframeLoad = () => {

  iframeLoaded.value = true

  installRealtimeScormListener()

}

onBeforeMount(() => {

  installScormApi()

  installRealtimeScormListener()

})

onMounted(() => {
  document.addEventListener('fullscreenchange', handleFullscreenChange)
  document.addEventListener('keydown', handleExpandedEscape)
  document.addEventListener('focusin', keepExpandedFocus)
  document.addEventListener('visibilitychange', handleVisibilityChange)
  window.addEventListener('pagehide', handlePageHide)

  startRealtimeScormTracking()
  startRealtimeServerSync()
  installProgressNavigationGuard()

  serverCompletionConfirmed.value = isLaravelExamReady(props.enrollment)

  if (serverCompletionConfirmed.value) {
    completionSyncInProgress.value = false
  }
})

onBeforeUnmount(() => {

  /* Persist the latest values before removing the SCORM API. */

  if (hasUnsyncedProgress.value) {
    startTrackedProgressCommit()
  }

  stopRealtimeScormTracking()
  stopRealtimeServerSync()
  clearNavigationSyncRetry()
  clearProgressCommitWatchdog()
  uninstallProgressNavigationGuard()

  uninstallScormApi()

  document.removeEventListener('fullscreenchange', handleFullscreenChange)
  document.removeEventListener('keydown', handleExpandedEscape)
  document.removeEventListener('focusin', keepExpandedFocus)
  document.removeEventListener('visibilitychange', handleVisibilityChange)
  window.removeEventListener('pagehide', handlePageHide)

})

</script>

<template>
  <Head :title="course.title || $t('ui-scorm-course')" />

  <section class="scorm-viewer-page" aria-labelledby="scorm-course-title">
    <header class="scorm-heading" :inert="isExpanded">
      <button type="button" class="back-link" @click="goBackToCourses">
        <i class="ri-arrow-left-line" aria-hidden="true"></i>
        {{ $t('ui-back-to-my-courses') }}
      </button>
      <h1 id="scorm-course-title">{{ course.title || $t('ui-scorm-course') }}</h1>
    </header>

    <div class="scorm-grid">
      <section
        ref="viewerShell"
        class="package-shell"
        :class="{ 'is-expanded': isExpanded }"
        :role="isExpanded ? 'dialog' : undefined"
        :aria-modal="isExpanded ? 'true' : undefined"
        :aria-label="$t('ui-course-viewer')"
      >
        <div class="package-toolbar">
          <div class="package-progress" :class="{ 'is-complete': isCourseProgressCompleted }">
            <span id="scorm-progress-label">{{ $t('t-course-progress') }}</span>
            <strong>{{ formattedCourseProgress }}%</strong>
            <div
              class="package-progress-track"
              role="progressbar"
              aria-labelledby="scorm-progress-label"
              aria-valuemin="0"
              aria-valuemax="100"
              :aria-valuenow="formattedCourseProgress"
              :aria-valuetext="formattedCourseProgress + '% · ' + progressStatusLabel"
            >
              <div :style="{ width: formattedCourseProgress + '%' }"></div>
            </div>
          </div>
          <button
            v-if="packageAvailable"
            type="button"
            class="fullscreen-button"
            :aria-label="$t('ui-toggle-fullscreen')"
            :aria-pressed="isFullscreen || isExpanded"
            :title="$t('ui-toggle-fullscreen')"
            @click="toggleFullscreen"
          >
            <i :class="isFullscreen || isExpanded ? 'ri-fullscreen-exit-line' : 'ri-fullscreen-line'" aria-hidden="true"></i>
          </button>
        </div>

        <div v-if="packageAvailable" class="package-stage" :aria-busy="!iframeLoaded">
          <div v-if="!iframeLoaded" class="package-state package-loader" role="status">
            <span class="spinner-border" aria-hidden="true"></span>
            <p>{{ $t('ui-loading-scorm-package') }}</p>
          </div>
          <iframe
            v-if="apiReady"
            :src="launchUrl"
            :title="course.title || $t('ui-scorm-course')"
            allow="fullscreen; autoplay"
            sandbox="allow-same-origin allow-scripts allow-forms allow-popups allow-modals allow-downloads allow-presentation"
            @load="handleIframeLoad"
          ></iframe>
        </div>
        <div v-else class="package-state package-stage">
          <i class="ri-file-warning-line" aria-hidden="true"></i>
          <h2>{{ $t('ui-scorm-package-unavailable') }}</h2>
          <p>{{ $t('ui-the-launch-file-could-not-be-found-please-contact-an-administrator') }}</p>
        </div>
      </section>

      <aside class="course-sidebar" aria-labelledby="scorm-course-details" :inert="isExpanded">
        <section v-if="usesFinalExam" class="exam-status">
          <h2>{{ $t('ui-final-exam') }}</h2>
          <p>{{ finalExamHelperText }}</p>
          <p class="exam-attempts">{{ $t('t-attempts-remaining') }} <strong>{{ attemptsRemaining }}</strong></p>
          <button v-if="canGoToExam" type="button" class="exam-button" @click="goToFinalExam">
            {{ $t('ui-go-to-final-exam') }}
            <i class="ri-arrow-right-line" aria-hidden="true"></i>
          </button>
          <span v-else-if="completionSyncInProgress" class="exam-attempts" role="status">
            {{ $t('ui-synchronizing') }}
          </span>
        </section>
        <section v-else class="exam-status">
          <h2>Certificate</h2>
          <Link v-if="certificationCompleted" class="exam-button" :href="route('learner-space.course-finish', enrollmentHashid)">
            View certificates
          </Link>
          <p v-else-if="enrollment.assessment_type === 'scorm'">Complete the course and pass its assessment.</p>
          <p v-else>Complete the course to earn your certificate.</p>
        </section>

        <section class="course-details">
          <h2 id="scorm-course-details">{{ $t('ui-course-details') }}</h2>
          <img v-if="course.image_url" class="course-cover" :src="course.image_url" alt="" />
          <p v-if="course.description" class="course-description">{{ course.description }}</p>
          <dl class="course-facts">
            <div v-if="course.category?.name">
              <dt>{{ $t('ui-category') }}</dt>
              <dd>{{ course.category.name }}</dd>
            </div>
            <div v-if="course.language">
              <dt>{{ $t('ui-language') }}</dt>
              <dd>{{ course.language }}</dd>
            </div>
            <div v-if="course.training_type">
              <dt>{{ $t('ui-training-type-label') }}</dt>
              <dd>{{ course.training_type }}</dd>
            </div>
            <div v-if="course.skill_level">
              <dt>{{ $t('ui-course-type') }}</dt>
              <dd>{{ course.skill_level }}</dd>
            </div>
            <div v-if="trainingRequest">
              <dt>{{ $t('ui-training-period') }}</dt>
              <dd>{{ trainingPeriodLabel }}</dd>
            </div>
            <div v-if="enrollment.expired_at || enrollment.duree_validite_formation">
              <dt>{{ $t(isExpired ? 'ui-expired' : 'ui-validity') }}</dt>
              <dd>
                {{ enrollment.expired_at
                  ? formatTrainingDate(String(enrollment.expired_at).slice(0, 10))
                  : $t('t-validity-months', { count: enrollment.duree_validite_formation }, Number(enrollment.duree_validite_formation)) }}
              </dd>
            </div>
          </dl>
          <div v-if="trainingRequest?.accreditations?.length" class="course-approvals">
            <h3>{{ $t('ui-requested-approvals') }}</h3>
            <ul>
              <li v-for="accreditation in trainingRequest.accreditations" :key="accreditation.id">
                {{ accreditation.name }}
              </li>
            </ul>
          </div>
        </section>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.scorm-viewer-page {
  max-inline-size: 120rem;
  margin-inline: auto;
  padding: clamp(1rem, 2vw, 1.75rem) var(--course-gutter) var(--course-gutter);
}

.scorm-heading {
  margin-block-end: 1.25rem;
}

.back-link {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  min-block-size: 2.75rem;
  padding: 0 0.375rem;
  margin-inline-start: -0.375rem;
  border: 0;
  border-radius: 0.375rem;
  background: transparent;
  color: var(--signal-deep);
  font-weight: 650;
  cursor: pointer;
}

.back-link:hover {
  text-decoration: underline;
  text-underline-offset: 0.18em;
}

.scorm-heading h1 {
  max-inline-size: 62ch;
  margin: 0.125rem 0 0;
  color: var(--ink);
  font-size: clamp(1.35rem, 1rem + 1.1vw, 2rem);
  font-weight: 700;
  line-height: 1.2;
  letter-spacing: -0.025em;
  overflow-wrap: anywhere;
}

.scorm-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-items: start;
  gap: clamp(1rem, 1.5vw, 1.5rem);
}

.package-shell,
.course-sidebar {
  min-inline-size: 0;
  border: 1px solid var(--sand);
  border-radius: var(--course-panel-radius);
  background: var(--chalk);
}

.package-toolbar {
  display: flex;
  align-items: center;
  gap: clamp(0.75rem, 2vw, 1.5rem);
  min-block-size: 4rem;
  padding: 0.625rem clamp(0.75rem, 1.5vw, 1.25rem);
}

.package-progress {
  flex: 1;
  min-inline-size: 0;
  display: grid;
  grid-template-columns: auto auto minmax(2rem, 1fr);
  align-items: center;
  gap: 0.75rem;
  color: var(--slate);
  font-size: 0.875rem;
  font-weight: 650;
}

.package-progress strong,
.exam-attempts strong,
.course-facts dd {
  color: var(--ink);
  font-variant-numeric: tabular-nums;
}

.package-progress strong {
  font-size: 1.125rem;
}

.package-progress-track {
  block-size: 0.375rem;
  overflow: hidden;
  border-radius: 1rem;
  background: var(--sand);
}

.package-progress-track > div {
  block-size: 100%;
  border-radius: inherit;
  background: var(--signal-deep);
  transition: width 180ms var(--ease-out);
}

.is-complete strong {
  color: var(--success-deep);
}

.is-complete .package-progress-track > div {
  background: var(--success-deep);
}

.fullscreen-button,
.exam-button {
  min-block-size: 2.75rem;
  border-radius: 0.5rem;
  cursor: pointer;
}

.fullscreen-button {
  flex: none;
  inline-size: 2.75rem;
  border: 1px solid var(--slate);
  background: var(--chalk);
  color: var(--ink);
  font-size: 1.25rem;
}

.fullscreen-button:is(:hover, :active) {
  background: var(--paper);
}

.package-stage {
  position: relative;
  block-size: clamp(22rem, 70svh, 42rem);
  overflow: hidden;
  border-radius: 0 0 calc(var(--course-panel-radius) - 1px) calc(var(--course-panel-radius) - 1px);
  background: var(--ink);
}

.package-stage iframe {
  display: block;
  inline-size: 100%;
  block-size: 100%;
  border: 0;
  background: var(--chalk);
}

.package-state {
  display: grid;
  place-content: center;
  justify-items: center;
  gap: 0.75rem;
  padding: 1.5rem;
  color: var(--chalk);
  text-align: center;
}

.package-state h2,
.package-state p {
  margin: 0;
  color: inherit;
}

.package-state h2 {
  font-size: 1.125rem;
}

.package-state p {
  max-inline-size: 36ch;
  color: var(--mist);
}

.package-state > i {
  color: var(--jet);
  font-size: 1.5rem;
}

.package-loader {
  position: absolute;
  inset: 0;
  z-index: 1;
  background: var(--ink);
}

.package-shell:is(:fullscreen, .is-expanded) {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  border: 0;
  border-radius: 0;
}

.package-shell:is(:fullscreen, .is-expanded) .package-stage {
  block-size: auto;
  border-radius: 0;
}

.package-shell.is-expanded {
  position: fixed;
  inset: 0;
  z-index: 5102;
}

:global(body:has(.package-shell.is-expanded)) {
  overflow: hidden;
}

.exam-status,
.course-details {
  padding: clamp(1rem, 1.6vw, 1.375rem);
}

.exam-status {
  border-bottom: 1px solid var(--sand);
}

.course-sidebar h2 {
  margin: 0 0 0.5rem;
  color: var(--ink);
  font-size: 1rem;
  font-weight: 700;
}

.course-sidebar p {
  margin: 0 0 0.75rem;
  color: var(--slate);
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.course-sidebar .exam-attempts {
  margin: 0;
  font-size: 0.875rem;
}

.exam-attempts strong {
  margin-inline-start: 0.25rem;
}

.exam-button {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  margin-block-start: 0.875rem;
  padding-inline: 0.875rem;
  border: 0;
  background: var(--signal-deep);
  color: var(--chalk);
  font-weight: 650;
}

.exam-button:is(:hover, :active) {
  background: var(--ink);
}

.course-cover {
  display: block;
  inline-size: 100%;
  aspect-ratio: 16 / 9;
  margin-block: 0.75rem;
  border-radius: 0.5rem;
  object-fit: cover;
}

.course-facts {
  margin: 0;
}

.course-facts > div {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
  gap: 0.625rem;
  padding-block: 0.625rem;
  border-bottom: 1px solid var(--sand);
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}

.course-facts > div:last-child {
  border-bottom: 0;
}

.course-facts dt {
  color: var(--slate);
  font-weight: 500;
}

.course-facts dd {
  margin: 0;
  text-align: end;
  font-weight: 650;
}

.course-approvals {
  margin-block-start: 0.75rem;
}

.course-approvals h3,
.course-approvals ul {
  margin: 0;
  color: var(--slate);
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}

.course-approvals ul {
  margin-block-start: 0.25rem;
  padding-inline-start: 1.25rem;
}

@media (min-width: 60rem) {
  .scorm-grid {
    grid-template-columns: minmax(0, 1fr) clamp(15rem, 21vw, 20rem);
  }

  .package-stage {
    block-size: clamp(26rem, calc(100svh - 17.75rem), 64rem);
  }
}

@media (max-width: 34rem) {
  .package-progress {
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 0.375rem 0.75rem;
  }

  .package-progress-track {
    grid-column: 1 / -1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .package-progress-track > div {
    transition: none;
  }

  .package-loader .spinner-border {
    animation: none;
  }
}
</style>
