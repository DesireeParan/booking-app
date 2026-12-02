<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

// Placeholder page for Phase 1. The real book detail design lands in Phase 6.
const props = defineProps<{
    book: { id: number };
}>();

const page = usePage();

// A refusal from ReserveBook arrives as a validation error on `book`, the same
// way a renewal refusal arrives on `loan`. Success arrives as a flash message.
const reserveForm = useForm({});

const refusal = computed(() => reserveForm.errors.book);
const success = computed(() => page.props.flash?.success);

function reserve() {
    reserveForm.post(`/books/${props.book.id}/reserve`, { preserveScroll: true });
}
</script>

<template>
    <div>
        <Head title="Book" />

        <h1>Book</h1>

        <p v-if="success">{{ success }}</p>
        <p v-if="refusal">{{ refusal }}</p>

        <button type="button" :disabled="reserveForm.processing" @click="reserve">Reserve</button>

        <pre>{{ JSON.stringify(props, null, 2) }}</pre>
    </div>
</template>
