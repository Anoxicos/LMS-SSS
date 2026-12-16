<script setup>
import { Head } from '@inertiajs/vue3'
import Layout from '@/Layouts/main.vue'
import PageHeader from '@/Components/page-header.vue'

defineOptions({ inheritAttrs: false })
</script>

<template>
  <Layout>
    <Head :title="$t('ui-courses')" />
    <PageHeader :title="$t('ui-courses')" :page-title="$t('ui-lms')" />
  </Layout>
</template>
