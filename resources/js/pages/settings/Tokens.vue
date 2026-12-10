<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { destroy, store } from '@/routes/settings/tokens';

// Placeholder page for Phase 8. The real design lands in Phase 6.
defineProps<{
    tokens: {
        id: number;
        name: string;
        last_used_at: string | null;
        created_at: string | null;
    }[];
    newToken: string | null;
    help: {
        purpose: string;
        graphiql: string;
    };
}>();

const form = useForm({
    name: '',
});

const submit = () => {
    form.post(store.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};

const revoke = (id: number) => {
    router.delete(destroy.url({ token: id }), { preserveScroll: true });
};
</script>

<template>
    <div>
        <Head title="API tokens" />

        <h1>API tokens</h1>

        <p>{{ help.purpose }}</p>
        <p>{{ help.graphiql }}</p>
        <pre>{ "Authorization": "Bearer YOUR_TOKEN" }</pre>

        <div v-if="newToken">
            <p>
                Your new token is shown below. Copy it now: it will not be shown
                again. A token is as powerful as your password.
            </p>
            <pre>{{ newToken }}</pre>
        </div>

        <form @submit.prevent="submit">
            <div>
                <label for="name">Token name</label>
                <input id="name" v-model="form.name" type="text" />
                <div v-if="form.errors.name">{{ form.errors.name }}</div>
            </div>

            <button type="submit" :disabled="form.processing">
                Create token
            </button>
        </form>

        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Last used</th>
                    <th>Created</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="token in tokens" :key="token.id">
                    <td>{{ token.name }}</td>
                    <td>{{ token.last_used_at ?? 'Never' }}</td>
                    <td>{{ token.created_at }}</td>
                    <td>
                        <button type="button" @click="revoke(token.id)">
                            Revoke
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
