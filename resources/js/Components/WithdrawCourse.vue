<script setup>
import { router } from '@inertiajs/vue3'
import Swal from 'sweetalert2'

const props = defineProps({ course: { type: Object, required: true } })

const withdraw = async () => {
  const result = await Swal.fire({
    title: 'Withdraw course',
    text: 'Training access will end immediately. Issued certificates stay valid unless revoked.',
    input: 'textarea',
    inputLabel: 'Reason',
    inputAttributes: { maxlength: 2000 },
    inputValidator: value => !value.trim() ? 'Enter a reason.' : undefined,
    confirmButtonText: 'Withdraw course',
    showCancelButton: true,
  })

  if (result.isConfirmed) {
    router.post(route('courses.withdraw', props.course.hashid), { reason: result.value.trim() }, {
      preserveScroll: true,
      onError: errors => Swal.fire({ title: 'Could not withdraw course', text: Object.values(errors).flat().join(' '), icon: 'error' }),
    })
  }
}
</script>

<template>
  <p v-if="course.withdrawn_at" class="text-danger">Withdrawn</p>
  <button v-else-if="$page.props.auth.user.roles.includes('Super-admin')" type="button"
    class="btn btn-outline-danger mb-3" @click="withdraw">
    Withdraw course
  </button>
</template>
