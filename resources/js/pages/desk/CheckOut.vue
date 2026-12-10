<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { store } from '@/routes/desk/loans';

// Placeholder page for Phase 2. The real design lands in Phase 6.
const page = usePage<{ flash: { success: string | null } }>();

const form = useForm({
    barcode: '',
    member_id: '',
});

const submit = () => {
    form.post(store.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};
</script>

<template>
    <div>
        <Head title="Check out" />

        <h1>Check out</h1>

        <p v-if="page.props.flash.success">{{ page.props.flash.success }}</p>

        <form @submit.prevent="submit">
            <div>
                <label for="barcode">Barcode</label>
                <input id="barcode" v-model="form.barcode" type="text" />
                <div v-if="form.errors.barcode">{{ form.errors.barcode }}</div>
            </div>

            <div>
                <label for="member_id">Member id</label>
                <input id="member_id" v-model="form.member_id" type="text" />
                <div v-if="form.errors.member_id">
                    {{ form.errors.member_id }}
                </div>
            </div>

            <button type="submit" :disabled="form.processing">Check out</button>
        </form>
    </div>
</template>
