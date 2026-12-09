<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watch } from 'vue';
import BookCard from '@/components/BookCard.vue';
import BookCardSkeleton from '@/components/BookCardSkeleton.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiChip from '@/components/ui/UiChip.vue';
import UiField from '@/components/ui/UiField.vue';
import UiPagination from '@/components/ui/UiPagination.vue';
import { useTranslations } from '@/composables/useTranslations';
import GuestLayout from '@/layouts/GuestLayout.vue';
import { index as catalogueRoute } from '@/routes/books';
import type {
    CatalogueFilters,
    Category,
    Paginated,
    PublicBook,
} from '@/types/catalogue';

/**
 * The public catalogue: search, filter, sort, page.
 *
 * The layout follows the catalogue frame in the design — page header with a
 * summary line, one filter row carrying the search box, the category chips
 * and the sort controls, then the card grid.
 *
 * Every card is typed against PublicBook, so no barcode or copy row can
 * reach this page. The staff controls in that frame — the availability
 * toggles, Export CSV, Add copies — are deliberately absent.
 */
const props = defineProps<{
    books: Paginated<PublicBook>;
    filters: CatalogueFilters;
    categories: Category[];
}>();

const { t } = useTranslations();

const search = ref(props.filters.search ?? '');

// A fresh server response is the source of truth for the box, so going back
// in the browser does not leave a stale term behind.
watch(
    () => props.filters.search,
    (value) => {
        search.value = value ?? '';
    },
);

/**
 * The filters as the visitor just set them, shown the instant they click
 * rather than after the round trip resolves. `apply` seeds this on every
 * call and the response clears it again, so a slow connection never shows
 * two different chips active at once.
 */
const pendingFilters = ref<Partial<CatalogueFilters> | null>(null);

const activeFilters = computed(() => ({
    ...props.filters,
    ...pendingFilters.value,
}));

/**
 * The card grid's own skeleton, shown only once a refinement has taken a
 * beat to answer — this is the one part of the page that is actually
 * waiting, so it is the only part that skeletonizes. The filter row above
 * it already shows its new state through the chips and buttons themselves.
 */
const showGridSkeleton = ref(false);
let gridSkeletonDelay: number | undefined;

onUnmounted(() => window.clearTimeout(gridSkeletonDelay));

/**
 * Ask the server for a filtered catalogue. Every filter goes through here,
 * so there is one place that decides what a query looks like.
 */
function apply(changes: Partial<CatalogueFilters>) {
    const query = {
        search: search.value || null,
        category: props.filters.category,
        available: props.filters.available ? 1 : null,
        sort: props.filters.sort,
        ...changes,
    };

    pendingFilters.value = changes;

    window.clearTimeout(gridSkeletonDelay);
    gridSkeletonDelay = window.setTimeout(() => {
        if (pendingFilters.value) {
            showGridSkeleton.value = true;
        }
    }, 120);

    router.get(catalogueRoute.url({ query }), undefined, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => {
            pendingFilters.value = null;
            showGridSkeleton.value = false;
            window.clearTimeout(gridSkeletonDelay);
        },
    });
}

const hasFilters = computed(
    () =>
        Boolean(activeFilters.value.search) ||
        activeFilters.value.category !== null ||
        activeFilters.value.available === true,
);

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

/**
 * The sort controls, as the design groups them on the right of the row.
 * Each names a value the Form Request already accepts.
 */
const sorts = computed(() => [
    { value: null, label: t('A–Z') },
    { value: 'available', label: t('Fewest on shelf') },
    { value: '-published_year', label: t('Newest first') },
]);

/** The total across every category, for the "All" chip. */
const totalTitles = computed(() =>
    props.categories.reduce(
        (sum, category) => sum + (category.books_count ?? 0),
        0,
    ),
);

const sortButtonClasses = (active: boolean) =>
    active
        ? 'rounded-r8 bg-bg-subtle px-s12 py-s4 text-caption-medium text-text-primary transition-colors duration-120'
        : 'rounded-r8 px-s12 py-s4 text-caption-medium text-text-muted transition-colors duration-120 hover:text-text-secondary';
</script>

<template>
    <GuestLayout current="catalogue">
        <Head :title="t('Catalogue')" />

        <div class="flex flex-col gap-s24">
            <!-- Page header: title, summary line, and the guest action. -->
            <div class="flex flex-col gap-s16">
                <div class="flex flex-col gap-s4">
                    <h1 class="text-heading text-text-primary sm:text-title">
                        {{ t('Books') }}
                    </h1>
                    <p class="text-body text-text-secondary">
                        {{
                            t(':titles titles across :categories categories.', {
                                titles: books.meta.total,
                                categories: categories.length,
                            })
                        }}
                        {{ t('Availability follows library time (Manila).') }}
                    </p>
                </div>
            </div>

            <!-- One filter row: search, category chips, sort. -->
            <div class="flex flex-wrap items-center gap-s8">
                <form
                    class="w-full sm:max-w-xs"
                    @submit.prevent="apply({ search: search || null })"
                >
                    <UiField
                        v-model="search"
                        :label="t('Search the catalogue')"
                        :placeholder="t('Search books')"
                        label-hidden
                        type="search"
                        name="search"
                    />
                </form>

                <UiChip
                    :active="activeFilters.category === null"
                    :count="totalTitles"
                    @click="apply({ category: null })"
                >
                    {{ t('All') }}
                </UiChip>

                <UiChip
                    v-for="(category, index) in categories"
                    :key="category.id"
                    :active="activeFilters.category === category.id"
                    :count="category.books_count ?? null"
                    :dot-class="dotFor(index)"
                    @click="apply({ category: category.id })"
                >
                    {{ category.name }}
                </UiChip>

                <div
                    class="flex w-full items-center gap-s4 overflow-x-auto rounded-r8 border border-border-default p-s4 sm:w-auto lg:ml-auto"
                    role="group"
                    :aria-label="t('Sort by')"
                >
                    <button
                        v-for="option in sorts"
                        :key="option.label"
                        type="button"
                        :class="
                            sortButtonClasses(
                                (activeFilters.sort ?? null) === option.value,
                            )
                        "
                        :aria-pressed="
                            (activeFilters.sort ?? null) === option.value
                        "
                        @click="apply({ sort: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-s12">
                <label
                    class="flex items-center gap-s8 text-caption text-text-secondary"
                >
                    <input
                        type="checkbox"
                        class="rounded-r4 border-border-strong bg-bg-subtle"
                        :checked="activeFilters.available === true"
                        @change="apply({ available: !filters.available })"
                    />
                    {{ t('Only show what is available now') }}
                </label>

                <span class="text-caption text-text-muted">
                    {{ t(':count books found', { count: books.meta.total }) }}
                </span>

                <UiButton
                    v-if="hasFilters"
                    variant="ghost"
                    size="sm"
                    @click="
                        search = '';
                        apply({
                            search: null,
                            category: null,
                            available: null,
                        });
                    "
                >
                    {{ t('Clear filters') }}
                </UiButton>
            </div>

            <div
                v-if="showGridSkeleton"
                class="grid grid-cols-1 gap-s12 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5"
                aria-hidden="true"
            >
                <BookCardSkeleton
                    v-for="n in Math.max(books.data.length, 5)"
                    :key="n"
                />
            </div>

            <div
                v-else-if="books.data.length > 0"
                class="grid grid-cols-1 gap-s12 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5"
            >
                <BookCard
                    v-for="book in books.data"
                    :key="book.id"
                    :book="book"
                />
            </div>

            <p v-else class="text-body text-text-secondary">
                {{ t('No books match what you searched for.') }}
            </p>

            <UiPagination
                :current-page="books.meta.current_page"
                :last-page="books.meta.last_page"
                :query="{
                    search: filters.search,
                    category: filters.category,
                    available: filters.available ? 1 : null,
                    sort: filters.sort,
                }"
            />
        </div>
    </GuestLayout>
</template>
