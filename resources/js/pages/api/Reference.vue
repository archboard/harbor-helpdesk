<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ApiReference } from '@scalar/api-reference';
import '@scalar/api-reference/style.css';
import { openapi } from '@/routes/api/v1';
</script>

<template>
  <div>
    <Head :title="$t('API reference')" />
    <ApiReference :configuration="{ url: openapi.url() }" />
  </div>
</template>
