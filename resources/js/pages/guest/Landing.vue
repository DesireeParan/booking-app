<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import BookCard from '@/components/BookCard.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiChip from '@/components/ui/UiChip.vue';
import UiField from '@/components/ui/UiField.vue';
import { useTranslations } from '@/composables/useTranslations';
import GuestLayout from '@/layouts/GuestLayout.vue';
import { register } from '@/routes';
import { index as books } from '@/routes/books';
import type { Category, PublicBook } from '@/types/catalogue';

/**
 * The library public front page.
 *
 * It is laid out like the catalogue frame in the design: a page header with
 * a summary line, a filter row of category chips, then the card grid. The
 * staff controls that sit in that frame — export, add copies, the per-card
 * toggles — are not here, because this page is what a visitor sees.
 *
 * Everything on it comes from the public resource, so there is nothing a
 * signed-out visitor may not see.
 */
const props = defineProps<{
    recent: { data: PublicBook[] };
    categories: Category[];
    stats: {
        titles: number;
        categories: number;
        copies: number;
        available: number;
    };
}>();

const { t } = useTranslations();

const search = ref('');

/** Hand the search over to the catalogue, which is what does the searching. */
function submitSearch() {
    router.get(books.url({ query: { search: search.value || null } }));
}

/**
 * The dot colours the design gives the category chips, in the order the
 * categories come back. The palette repeats if a library adds more.
 */
const DOTS = [
    'bg-status-warn-text',
    'bg-status-ok-text',
    'bg-status-info-text',
    'bg-status-danger-text',
    'bg-text-secondary',
];

const dotFor = (index: number) => DOTS[index % DOTS.length];

/** The summary line under the title, as the design words it. */
const summary = computed(() =>
    t(':titles titles across :categories categories.', {
        titles: props.stats.titles,
        categories: props.stats.categories,
    }),
);
</script>

<template>
    <GuestLayout
        current="home"
        :copies="stats.copies"
        :available="stats.available"
    >
        <Head :title="t('Welcome')" />

        <div class="flex flex-col gap-s24">
            <!-- Page header: title, summary line, and the one call to action
                 a guest has. The design puts its actions on this row. -->
            <div
                class="flex flex-col gap-s16 sm:flex-row sm:items-start sm:justify-between"
            >
                <div class="flex flex-col gap-s4">
                    <h1 class="text-heading text-text-primary sm:text-title">
                        {{ t('Borrow from the whole collection') }}
                    </h1>
                    <p class="text-body text-text-secondary">
                        {{ summary }}
                        {{ t('Availability follows library time (Manila).') }}
                    </p>
                </div>

                <div class="flex shrink-0 items-center gap-s8">
                    <UiButton variant="ghost" :href="books.url()">
                        {{ t('Browse catalogue') }}
                    </UiButton>
                    <UiButton :href="register.url()">
                        {{ t('Join the library') }}
                    </UiButton>
                </div>
            </div>

            <!-- Filter row: the search field and the category chips, on one
                 line as the design draws them. -->
            <div class="flex flex-wrap items-center gap-s8">
                <form class="w-full sm:max-w-xs" @submit.prevent="submitSearch">
                    <UiField
                        v-model="search"
                        :label="t('Search the catalogue')"
                        :placeholder="t('Search books')"
                        label-hidden
                        type="search"
                        name="search"
                    />
                </form>

                <UiChip :count="stats.titles" active @click="submitSearch">
                    {{ t('All') }}
                </UiChip>

                <UiChip
                    v-for="(category, index) in categories"
                    :key="category.id"
                    :count="category.books_count ?? null"
                    :dot-class="dotFor(index)"
                    @click="
                        router.get(
                            books.url({ query: { category: category.id } }),
                        )
                    "
                >
                    {{ category.name }}
                </UiChip>
            </div>

            <!-- Recent additions, in the card grid the design uses. -->
            <section class="flex flex-col gap-s12">
                <div class="flex items-baseline justify-between gap-s16">
                    <h2 class="text-subheading text-text-primary">
                        {{ t('Recent additions') }}
                    </h2>
                    <UiButton variant="ghost" size="sm" :href="books.url()">
                        {{ t('See the whole catalogue') }}
                    </UiButton>
                </div>

                <div
                    v-if="recent.data.length > 0"
                    class="grid grid-cols-1 gap-s12 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5"
                >
                    <BookCard
                        v-for="book in recent.data"
                        :key="book.id"
                        :book="book"
                    />
                </div>

                <p v-else class="text-body text-text-secondary">
                    {{ t('There is nothing in the catalogue yet.') }}
                </p>
            </section>
        </div>
    </GuestLayout>
</template>
