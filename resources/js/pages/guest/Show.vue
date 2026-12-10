<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import AvailabilityBadge from '@/components/AvailabilityBadge.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiCard from '@/components/ui/UiCard.vue';
import { useTranslations } from '@/composables/useTranslations';
import GuestLayout from '@/layouts/GuestLayout.vue';
import { login } from '@/routes';
import { index as books } from '@/routes/books';
import type { PublicBookDetail } from '@/types/catalogue';

/**
 * A book's public page.
 *
 * There is no copies table here and no reserve button: reserving needs an
 * account, so the panel's action is to log in. The page is typed against
 * PublicBookDetail, which carries no copy list to render.
 */
const props = defineProps<{ book: { data: PublicBookDetail } }>();

const { t } = useTranslations();

const book = computed(() => props.book.data);

const byline = computed(() =>
    book.value.authors.length > 0
        ? book.value.authors.join(', ')
        : t('Author unknown'),
);

const isAvailable = computed(() => book.value.available_copies_count > 0);
</script>

<template>
    <GuestLayout current="catalogue">
        <Head :title="book.title" />

        <div class="flex flex-col gap-s24">
            <UiButton variant="ghost" size="sm" :href="books.url()">
                {{ t('Back to the catalogue') }}
            </UiButton>

            <div class="grid gap-s24 md:grid-cols-[240px_1fr] md:gap-s32">
                <div class="mx-auto w-full max-w-[200px] md:mx-0 md:max-w-none">
                    <img
                        v-if="book.cover_path"
                        :src="`/storage/${book.cover_path}`"
                        :alt="t('Cover of :title', { title: book.title })"
                        class="w-full rounded-r12 border border-border-default object-cover"
                    />
                    <div
                        v-else
                        class="flex aspect-[2/3] w-full items-center justify-center rounded-r12 border border-border-default bg-bg-subtle text-caption text-text-muted"
                    >
                        {{ t('No cover') }}
                    </div>
                </div>

                <div class="flex flex-col gap-s16">
                    <div class="flex flex-col gap-s8">
                        <h1
                            class="text-heading text-text-primary sm:text-title"
                        >
                            {{ book.title }}
                        </h1>
                        <p class="text-body-strong text-text-secondary">
                            {{ byline }}
                        </p>
                        <div class="flex flex-wrap items-center gap-s8">
                            <span
                                v-if="book.category"
                                class="text-caption text-text-muted"
                            >
                                {{ book.category }}
                            </span>
                            <span
                                v-if="book.published_year"
                                class="text-caption text-text-muted"
                            >
                                {{ book.published_year }}
                            </span>
                        </div>
                    </div>

                    <p
                        v-if="book.description"
                        class="text-body text-text-secondary"
                    >
                        {{ book.description }}
                    </p>

                    <dl v-if="book.isbn" class="flex gap-s8">
                        <dt class="text-caption text-text-muted">
                            {{ t('ISBN') }}
                        </dt>
                        <dd class="text-caption text-text-secondary">
                            {{ book.isbn }}
                        </dd>
                    </dl>

                    <UiCard class="flex flex-col gap-s12">
                        <h2 class="text-subheading text-text-primary">
                            {{ t('Availability') }}
                        </h2>

                        <AvailabilityBadge
                            :available="book.available_copies_count"
                            :total="book.copies_count"
                        />

                        <p class="text-body text-text-secondary">
                            {{
                                isAvailable
                                    ? t('A copy is on the shelf right now.')
                                    : t(
                                          'Every copy is out. Members can join the queue for the next one.',
                                      )
                            }}
                        </p>

                        <UiButton :href="login.url()">
                            {{ t('Log in to reserve') }}
                        </UiButton>

                        <p class="text-caption text-text-muted">
                            {{
                                t(
                                    'You need a library account to reserve a book.',
                                )
                            }}
                        </p>
                    </UiCard>
                </div>
            </div>
        </div>
    </GuestLayout>
</template>
