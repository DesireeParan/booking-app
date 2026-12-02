<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

// Placeholder page for Phase 1. The real book detail design lands in Phase 6.
const props = defineProps<{
    book: unknown;
}>();
</script>

<template>
    <div>
        <Head title="Book" />

        <h1>Book</h1>

        <pre>{{ JSON.stringify(props, null, 2) }}</pre>
    </div>
</template>
