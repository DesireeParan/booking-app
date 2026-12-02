<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

// Placeholder page for Phase 1. The real catalogue design lands in Phase 6.
const props = defineProps<{
    books: unknown;
    filters: unknown;
    categories: unknown;
}>();
</script>

<template>
    <div>
        <Head title="Books" />

        <h1>Books</h1>

        <pre>{{ JSON.stringify(props, null, 2) }}</pre>
    </div>
</template>
