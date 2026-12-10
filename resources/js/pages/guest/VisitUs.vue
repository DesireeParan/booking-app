<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import UiCard from '@/components/ui/UiCard.vue';
import { useTranslations } from '@/composables/useTranslations';
import GuestLayout from '@/layouts/GuestLayout.vue';

/**
 * Where the library is and when it is open, as its own page rather than a
 * section of the landing page, so it can be linked to and read on its own.
 */
const { t } = useTranslations();

/** The opening hours, as the library keeps them. */
const openingHours = [
    { days: 'Monday to Friday', hours: '9:00 – 19:00' },
    { days: 'Saturday', hours: '9:00 – 17:00' },
    { days: 'Sunday', hours: 'Closed' },
];
</script>

<template>
    <GuestLayout current="visit-us">
        <Head :title="t('Visit us')" />

        <div class="flex flex-col gap-s24">
            <div class="flex flex-col gap-s4">
                <h1 class="text-heading text-text-primary sm:text-title">
                    {{ t('Where to find us') }}
                </h1>
                <p class="text-body text-text-secondary">
                    {{ t('123 Mabini Street, Manila') }}
                </p>
            </div>

            <UiCard class="flex max-w-xl flex-col gap-s16">
                <div class="flex flex-col gap-s4">
                    <h4 class="text-caption-medium text-text-primary">
                        {{ t('Opening hours') }}
                    </h4>
                    <dl class="flex flex-col gap-s4">
                        <div
                            v-for="entry in openingHours"
                            :key="entry.days"
                            class="flex justify-between gap-s12"
                        >
                            <dt class="text-caption text-text-secondary">
                                {{ t(entry.days) }}
                            </dt>
                            <dd class="text-caption text-text-primary">
                                {{ t(entry.hours) }}
                            </dd>
                        </div>
                    </dl>
                    <p class="text-caption text-text-muted">
                        {{ t('All times are Manila time.') }}
                    </p>
                </div>

                <div
                    class="flex flex-col gap-s4 border-t border-border-default pt-s12"
                >
                    <h4 class="text-caption-medium text-text-primary">
                        {{ t('Getting here') }}
                    </h4>
                    <p class="text-caption text-text-secondary">
                        {{
                            t(
                                'A five-minute walk from Pasig City Hall. Jeepneys bound for Pasig Public Market stop at the corner.',
                            )
                        }}
                    </p>
                </div>

                <div
                    class="flex flex-col gap-s4 border-t border-border-default pt-s12"
                >
                    <h4 class="text-caption-medium text-text-primary">
                        {{ t('Contact') }}
                    </h4>
                    <p class="text-caption text-text-secondary">
                        {{ t('(02) 8641 1000') }}
                    </p>
                    <p class="text-caption text-text-secondary">
                        {{ t('library@pasigcity.gov.ph') }}
                    </p>
                </div>
            </UiCard>
        </div>
    </GuestLayout>
</template>
