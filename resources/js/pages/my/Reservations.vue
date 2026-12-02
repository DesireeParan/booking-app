<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

// Placeholder page for Phase 1. The real design lands in Phase 6.
const props = defineProps<{
    reservations: unknown;
    filters: unknown;
}>();
</script>

<template>
    <div>
        <Head title="My reservations" />

        <h1>My reservations</h1>

        <pre>{{ JSON.stringify(props, null, 2) }}</pre>
    </div>
</template>
