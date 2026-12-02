<script setup lang="ts">
import { computed } from 'vue';
import { Form, Head, usePage } from '@inertiajs/vue3';
import { logout } from '@/routes';

const page = usePage();

const user = computed(() => page.props.auth.user);
</script>

<template>
    <Head title="Dashboard" />

    <div
        class="min-h-screen bg-[#FDFDFC] text-[#1b1b18] dark:bg-[#0a0a0a] dark:text-[#EDEDEC]"
    >
        <header
            class="border-b border-[#e3e3e0] bg-white dark:border-[#3E3E3A] dark:bg-[#161615]"
        >
            <div
                class="mx-auto flex max-w-5xl items-center justify-between gap-4 px-6 py-4"
            >
                <span class="font-medium">Dashboard</span>

                <div class="flex items-center gap-4">
                    <span class="text-sm text-[#706f6c] dark:text-[#A1A09A]">
                        {{ user.email }}
                    </span>
                    <Form v-bind="logout.form()" v-slot="{ processing }">
                        <button
                            type="submit"
                            :disabled="processing"
                            class="rounded-md border border-[#e3e3e0] px-3 py-1.5 text-sm font-medium disabled:opacity-60 dark:border-[#3E3E3A]"
                        >
                            Log out
                        </button>
                    </Form>
                </div>
            </div>
        </header>

        <main class="mx-auto max-w-5xl px-6 py-10">
            <h1 class="text-2xl font-medium">Welcome back, {{ user.name }}</h1>
            <p class="mt-1 text-sm text-[#706f6c] dark:text-[#A1A09A]">
                You're signed in. Your bookings will appear here.
            </p>

            <div
                class="mt-8 rounded-lg bg-white p-6 shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]"
            >
                <h2 class="font-medium">Upcoming bookings</h2>
                <p class="mt-1 text-sm text-[#706f6c] dark:text-[#A1A09A]">
                    You don't have any bookings yet.
                </p>
            </div>
        </main>
    </div>
</template>
