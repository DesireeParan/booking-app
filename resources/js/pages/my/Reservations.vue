<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

// Placeholder page for Phase 1. The real design lands in Phase 6.
const props = defineProps<{
    reservations: { data: Array<{ id: number; status: string }> };
    filters: unknown;
}>();

const page = usePage();

// A refusal from CancelReservation arrives as a validation error on
// `reservation`. Success arrives as a flash message.
const cancelForm = useForm({});

const refusal = computed(() => cancelForm.errors.reservation);
const success = computed(() => page.props.flash?.success);

// Only a live reservation has anything to cancel; the action refuses the rest.
const cancellable = (status: string) => status === 'waiting' || status === 'ready';

function cancel(id: number) {
    cancelForm.delete(`/my/reservations/${id}`, { preserveScroll: true });
}
</script>

<template>
    <div>
        <Head title="My reservations" />

        <h1>My reservations</h1>

        <p v-if="success">{{ success }}</p>
        <p v-if="refusal">{{ refusal }}</p>

        <ul>
            <li v-for="reservation in props.reservations.data" :key="reservation.id">
                #{{ reservation.id }} — {{ reservation.status }}
                <button
                    v-if="cancellable(reservation.status)"
                    type="button"
                    :disabled="cancelForm.processing"
                    @click="cancel(reservation.id)"
                >
                    Cancel
                </button>
            </li>
        </ul>

        <pre>{{ JSON.stringify(props, null, 2) }}</pre>
    </div>
</template>
