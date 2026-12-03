<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { renew } from '@/routes/my/loans';

// Placeholder page for Phase 1. The real design lands in Phase 6.
// can_renew and renewal_refusal come from the server, which asks the same
// RenewLoan action that a click would run, so the button is never offered on
// a guess of this page's own.
type LoanRow = {
    id: number;
    title?: string | null;
    due_at: string;
    returned_at: string | null;
    can_renew: boolean;
    renewal_refusal: string | null;
};

const props = defineProps<{
    loans: { data: LoanRow[] };
    filters: unknown;
}>();

const page = usePage<{ flash: { success: string | null } }>();

const form = useForm({});
const refusedLoanId = ref<number | null>(null);
// CI PROBE: deliberate type error, a string assigned to a number field.
const ciTypeProbe: number = props.loans.data[0].title;
// The refusal comes back as a validation error named `loan`.
const refusal = computed(
    () => (form.errors as Record<string, string | undefined>).loan,
);

const renewLoan = (loanId: number) => {
    refusedLoanId.value = null;

    form.post(renew.url(loanId), {
        preserveScroll: true,
        onError: () => {
            refusedLoanId.value = loanId;
        },
    });
};
</script>

<template>
    <div>
        <Head title="My loans" />

        <h1>My loans</h1>

        <p v-if="page.props.flash.success">{{ page.props.flash.success }}</p>

        <ul>
            <li v-for="loan in props.loans.data" :key="loan.id">
                {{ loan.title }} · due {{ loan.due_at }}

                <button
                    v-if="loan.returned_at === null"
                    type="button"
                    :disabled="!loan.can_renew || form.processing"
                    @click="renewLoan(loan.id)"
                >
                    Renew
                </button>

                <small v-if="loan.returned_at === null && !loan.can_renew">{{
                    loan.renewal_refusal
                }}</small>

                <div v-if="refusedLoanId === loan.id && refusal">
                    {{ refusal }}
                </div>
            </li>
        </ul>

        <pre>{{ JSON.stringify(props, null, 2) }}</pre>
    </div>
</template>
