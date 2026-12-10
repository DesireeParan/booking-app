<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { returnMethod as returnLoan } from '@/routes/desk/loans';

// Placeholder page for Phase 2. The real design lands in Phase 6.
// The desk route is keyed by loan id, so this form takes the loan id. Looking
// a loan up by the copy's barcode is not built yet.
const page = usePage<{ flash: { success: string | null } }>();

const form = useForm({
    loan_id: '',
});

const submit = () => {
    form.post(returnLoan.url(Number(form.loan_id)), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};
</script>

<template>
    <div>
        <Head title="Return" />

        <h1>Return a book</h1>

        <p v-if="page.props.flash.success">{{ page.props.flash.success }}</p>

        <form @submit.prevent="submit">
            <div>
                <label for="loan_id">Loan id</label>
                <input
                    id="loan_id"
                    v-model="form.loan_id"
                    type="text"
                    inputmode="numeric"
                    pattern="[0-9]+"
                    required
                />
                <div v-if="form.errors.loan_id">{{ form.errors.loan_id }}</div>
            </div>

            <button type="submit" :disabled="form.processing">Return</button>
        </form>
    </div>
</template>
