<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import UiButton from '@/components/ui/UiButton.vue';
import UiCard from '@/components/ui/UiCard.vue';
import { useTranslations } from '@/composables/useTranslations';
import GuestLayout from '@/layouts/GuestLayout.vue';
import { register } from '@/routes';

/**
 * How a Pasig City resident becomes a member, as its own page rather than a
 * section of the landing page, so it can be linked to and read on its own.
 */
const { t } = useTranslations();

/** The steps the design walks a prospective member through, in order. */
const joinSteps = [
    'Create an account online with your name and email.',
    'Bring a valid ID and proof of Pasig City residence to the desk.',
    'Staff issue your library card on the spot. Start borrowing the same day.',
];

/** What a visitor should have with them before they come to the desk. */
const joinRequirements = [
    'One valid government-issued ID',
    'Proof of Pasig City residence (a utility bill or barangay certificate)',
    'Residents only. Non-residents may read in-library without a card.',
];
</script>

<template>
    <GuestLayout current="how-to-join">
        <Head :title="t('How to join')" />

        <div class="flex flex-col gap-s24">
            <div class="flex flex-col gap-s4">
                <h1 class="text-heading text-text-primary sm:text-title">
                    {{ t('How to join') }}
                </h1>
                <p class="text-body text-text-secondary">
                    {{ t('Membership is free for Pasig City residents.') }}
                </p>
            </div>

            <UiCard class="flex max-w-xl flex-col gap-s16">
                <ol class="flex flex-col gap-s8">
                    <li
                        v-for="(step, index) in joinSteps"
                        :key="step"
                        class="flex gap-s8"
                    >
                        <span
                            class="flex size-5 shrink-0 items-center justify-center rounded-full bg-action-primary-bg text-caption-medium text-action-primary-text"
                            aria-hidden="true"
                        >
                            {{ index + 1 }}
                        </span>
                        <span class="text-caption text-text-secondary">
                            {{ t(step) }}
                        </span>
                    </li>
                </ol>

                <div
                    class="flex flex-col gap-s4 border-t border-border-default pt-s12"
                >
                    <h4 class="text-caption-medium text-text-primary">
                        {{ t('What to bring') }}
                    </h4>
                    <ul class="flex flex-col gap-s4">
                        <li
                            v-for="requirement in joinRequirements"
                            :key="requirement"
                            class="text-caption text-text-secondary"
                        >
                            {{ t(requirement) }}
                        </li>
                    </ul>
                </div>

                <UiButton
                    variant="secondary"
                    size="sm"
                    :href="register.url()"
                    class="self-start"
                >
                    {{ t('Join the library') }}
                </UiButton>
            </UiCard>
        </div>
    </GuestLayout>
</template>
