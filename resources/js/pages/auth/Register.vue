<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { store } from '@/routes/register';
import { login } from '@/routes';
</script>

<template>
    <Head title="Register" />

    <div
        class="flex min-h-screen flex-col items-center justify-center bg-[#FDFDFC] p-6 text-[#1b1b18] lg:p-8 dark:bg-[#0a0a0a] dark:text-[#EDEDEC]"
    >
        <div class="w-full max-w-md">
            <div class="mb-8 text-center">
                <h1 class="text-2xl font-medium">Create an account</h1>
                <p class="mt-1 text-sm text-[#706f6c] dark:text-[#A1A09A]">
                    Enter your details below to get started
                </p>
            </div>

            <Form
                v-bind="store.form()"
                :reset-on-success="['password', 'password_confirmation']"
                class="flex flex-col gap-5 rounded-lg bg-white p-6 shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]"
                v-slot="{ errors, processing }"
            >
                <div class="flex flex-col gap-1.5">
                    <label for="name" class="text-sm font-medium">Name</label>
                    <input
                        id="name"
                        v-focus
                        type="text"
                        name="name"
                        required
                        autocomplete="name"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm outline-none focus:border-[#1b1b18] dark:border-[#3E3E3A] dark:focus:border-[#EDEDEC]"
                    />
                    <p
                        v-if="errors.name"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.name }}
                    </p>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label for="email" class="text-sm font-medium"
                        >Email address</label
                    >
                    <input
                        id="email"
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
                    <label for="password" class="text-sm font-medium"
                        >Password</label
                    >
                    <input
                        id="password"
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
                    {{ processing ? 'Creating account...' : 'Create account' }}
                </button>
            </Form>

            <p
                class="mt-6 text-center text-sm text-[#706f6c] dark:text-[#A1A09A]"
            >
                Already have an account?
                <Link :href="login()" class="underline underline-offset-4"
                    >Log in</Link
                >
            </p>
        </div>
    </div>
</template>
