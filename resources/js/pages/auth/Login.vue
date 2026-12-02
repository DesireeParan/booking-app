<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import { register } from '@/routes';

defineProps<{
    canResetPassword?: boolean;
    status?: string;
}>();
</script>

<template>
    <Head title="Log in" />

    <div
        class="flex min-h-screen flex-col items-center justify-center bg-[#FDFDFC] p-6 text-[#1b1b18] lg:p-8 dark:bg-[#0a0a0a] dark:text-[#EDEDEC]"
    >
        <div class="w-full max-w-md">
            <div class="mb-8 text-center">
                <h1 class="text-2xl font-medium">Log in</h1>
                <p class="mt-1 text-sm text-[#706f6c] dark:text-[#A1A09A]">
                    Enter your email and password below to continue
                </p>
            </div>

            <div
                v-if="status"
                class="mb-6 rounded-md bg-green-50 p-3 text-sm font-medium text-green-700 dark:bg-green-950 dark:text-green-400"
            >
                {{ status }}
            </div>

            <Form
                v-bind="store.form()"
                :reset-on-success="['password']"
                class="flex flex-col gap-5 rounded-lg bg-white p-6 shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]"
                v-slot="{ errors, processing }"
            >
                <div class="flex flex-col gap-1.5">
                    <label for="email" class="text-sm font-medium"
                        >Email address</label
                    >
                    <input
                        id="email"
                        v-focus
                        type="email"
                        name="email"
                        required
                        autocomplete="email"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm outline-none focus:border-[#1b1b18] dark:border-[#3E3E3A] dark:focus:border-[#EDEDEC]"
                    />
                    <p
                        v-if="errors.email"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.email }}
                    </p>
                </div>

                <div class="flex flex-col gap-1.5">
                    <div class="flex items-center justify-between">
                        <label for="password" class="text-sm font-medium"
                            >Password</label
                        >
                        <Link
                            v-if="canResetPassword"
                            :href="request()"
                            class="text-sm text-[#706f6c] underline underline-offset-4 dark:text-[#A1A09A]"
                        >
                            Forgot password?
                        </Link>
                    </div>
                    <input
                        id="password"
                        type="password"
                        name="password"
                        required
                        autocomplete="current-password"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm outline-none focus:border-[#1b1b18] dark:border-[#3E3E3A] dark:focus:border-[#EDEDEC]"
                    />
                    <p
                        v-if="errors.password"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.password }}
                    </p>
                </div>

                <label class="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        name="remember"
                        value="1"
                        class="rounded border-[#e3e3e0] dark:border-[#3E3E3A]"
                    />
                    Remember me
                </label>

                <button
                    type="submit"
                    :disabled="processing"
                    class="mt-1 rounded-md bg-[#1b1b18] px-4 py-2 text-sm font-medium text-white disabled:opacity-60 dark:bg-[#EDEDEC] dark:text-[#1C1C1A]"
                >
                    {{ processing ? 'Logging in...' : 'Log in' }}
                </button>
            </Form>

            <p
                class="mt-6 text-center text-sm text-[#706f6c] dark:text-[#A1A09A]"
            >
                Don't have an account?
                <Link :href="register()" class="underline underline-offset-4"
                    >Sign up</Link
                >
            </p>
        </div>
    </div>
</template>
