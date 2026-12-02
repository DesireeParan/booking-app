<script setup lang="ts">
import { ref } from 'vue';
import { Form, Head } from '@inertiajs/vue3';
import { store } from '@/routes/two-factor/login';

const useRecoveryCode = ref(false);
</script>

<template>
    <Head title="Two-factor confirmation" />

    <div
        class="flex min-h-screen flex-col items-center justify-center bg-[#FDFDFC] p-6 text-[#1b1b18] lg:p-8 dark:bg-[#0a0a0a] dark:text-[#EDEDEC]"
    >
        <div class="w-full max-w-md">
            <div class="mb-8 text-center">
                <h1 class="text-2xl font-medium">Two-factor confirmation</h1>
                <p class="mt-1 text-sm text-[#706f6c] dark:text-[#A1A09A]">
                    {{
                        useRecoveryCode
                            ? 'Enter one of your emergency recovery codes'
                            : 'Enter the code from your authenticator app'
                    }}
                </p>
            </div>

            <Form
                v-bind="store.form()"
                class="flex flex-col gap-5 rounded-lg bg-white p-6 shadow-[inset_0px_0px_0px_1px_rgba(26,26,0,0.16)] dark:bg-[#161615] dark:shadow-[inset_0px_0px_0px_1px_#fffaed2d]"
                v-slot="{ errors, processing }"
            >
                <div v-if="!useRecoveryCode" class="flex flex-col gap-1.5">
                    <label for="code" class="text-sm font-medium"
                        >Authentication code</label
                    >
                    <input
                        id="code"
                        v-focus
                        type="text"
                        name="code"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm outline-none focus:border-[#1b1b18] dark:border-[#3E3E3A] dark:focus:border-[#EDEDEC]"
                    />
                    <p
                        v-if="errors.code"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.code }}
                    </p>
                </div>

                <div v-else class="flex flex-col gap-1.5">
                    <label for="recovery_code" class="text-sm font-medium"
                        >Recovery code</label
                    >
                    <input
                        id="recovery_code"
                        v-focus
                        type="text"
                        name="recovery_code"
                        autocomplete="one-time-code"
                        class="rounded-md border border-[#e3e3e0] bg-transparent px-3 py-2 text-sm outline-none focus:border-[#1b1b18] dark:border-[#3E3E3A] dark:focus:border-[#EDEDEC]"
                    />
                    <p
                        v-if="errors.recovery_code"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ errors.recovery_code }}
                    </p>
                </div>

                <button
                    type="submit"
                    :disabled="processing"
                    class="mt-1 rounded-md bg-[#1b1b18] px-4 py-2 text-sm font-medium text-white disabled:opacity-60 dark:bg-[#EDEDEC] dark:text-[#1C1C1A]"
                >
                    {{ processing ? 'Verifying...' : 'Continue' }}
                </button>

                <button
                    type="button"
                    class="text-sm text-[#706f6c] underline underline-offset-4 dark:text-[#A1A09A]"
                    @click="useRecoveryCode = !useRecoveryCode"
                >
                    {{
                        useRecoveryCode
                            ? 'Use an authentication code'
                            : 'Use a recovery code'
                    }}
                </button>
            </Form>
        </div>
    </div>
</template>
