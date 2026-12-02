<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { update } from '@/routes/password';

defineProps<{
    email: string;
    token: string;
}>();
</script>

<template>
    <Head title="Reset password" />

    <div
        class="flex min-h-screen flex-col items-center justify-center bg-[#FDFDFC] p-6 text-[#1b1b18] lg:p-8 dark:bg-[#0a0a0a] dark:text-[#EDEDEC]"
    >
        <div class="w-full max-w-md">
            <div class="mb-8 text-center">
                <h1 class="text-2xl font-medium">Reset password</h1>
                <p class="mt-1 text-sm text-[#706f6c] dark:text-[#A1A09A]">
                    Choose a new password for your account
                </p>
            </div>

            <Form
                v-bind="update.form()"
                class="flex flex-col gap-5 rounded-lg bg-white p-6 shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]"
                v-slot="{ errors, processing }"
            >
                <input type="hidden" name="token" :value="token" />

                <div class="flex flex-col gap-1.5">
                    <label for="email" class="text-sm font-medium"
                        >Email address</label
                    >
                    <input
                        id="email"
                        type="email"
                        name="email"
                        required
                        readonly
                        :value="email"
                        autocomplete="email"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm text-[#706f6c] outline-none dark:border-[#3E3E3A] dark:text-[#A1A09A]"
                    />
                    <p
                        v-if="errors.email"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.email }}
                    </p>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label for="password" class="text-sm font-medium"
                        >New password</label
                    >
                    <input
                        id="password"
                        v-focus
                        type="password"
                        name="password"
                        required
                        autocomplete="new-password"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm outline-none focus:border-[#1b1b18] dark:border-[#3E3E3A] dark:focus:border-[#EDEDEC]"
                    />
                    <p
                        v-if="errors.password"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.password }}
                    </p>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label
                        for="password_confirmation"
                        class="text-sm font-medium"
                    >
                        Confirm password
                    </label>
                    <input
                        id="password_confirmation"
                        type="password"
                        name="password_confirmation"
                        required
                        autocomplete="new-password"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm outline-none focus:border-[#1b1b18] dark:border-[#3E3E3A] dark:focus:border-[#EDEDEC]"
                    />
                    <p
                        v-if="errors.password_confirmation"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.password_confirmation }}
                    </p>
                </div>

                <button
                    type="submit"
                    :disabled="processing"
                    class="mt-1 rounded-md bg-[#1b1b18] px-4 py-2 text-sm font-medium text-white disabled:opacity-60 dark:bg-[#EDEDEC] dark:text-[#1C1C1A]"
                >
                    {{ processing ? 'Resetting...' : 'Reset password' }}
                </button>
            </Form>
        </div>
    </div>
</template>
