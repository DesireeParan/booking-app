<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useTranslations } from '@/composables/useTranslations';
import { index } from '@/routes/books';

/**
 * Previous / next paging, with a spoken position between them.
 *
 * The wording is translated here rather than taken from Laravel's own
 * pagination links, whose labels arrive HTML-escaped and in English only.
 */
const props = defineProps<{
    currentPage: number;
    lastPage: number;
    /** The query the page is already filtered by, so paging keeps it. */
    query: Record<string, string | number | boolean | null>;
}>();

const { t } = useTranslations();

function urlForPage(page: number) {
    // Wayfinder owns the path, so the URL survives a change to the route.
    return index.url({
        query: { ...props.query, page: page > 1 ? page : null },
    });
}

const hasPrevious = computed(() => props.currentPage > 1);
const hasNext = computed(() => props.currentPage < props.lastPage);

const linkClasses =
    'inline-flex min-h-11 items-center rounded-r8 border border-border-default px-s16 py-s8 text-body-medium text-text-primary duration-120 transition-[transform,border-color] hover:scale-[1.02] hover:border-border-strong active:scale-95';
const disabledClasses =
    'inline-flex min-h-11 items-center rounded-r8 border border-border-default px-s16 py-s8 text-body-medium text-text-muted opacity-50';
</script>

<template>
    <nav
        v-if="lastPage > 1"
        class="flex items-center justify-between gap-s16 pt-s24"
        :aria-label="t('Pagination')"
    >
        <Link
            v-if="hasPrevious"
            :href="urlForPage(currentPage - 1)"
            :class="linkClasses"
            preserve-scroll
        >
            {{ t('Previous') }}
        </Link>
        <span v-else :class="disabledClasses">{{ t('Previous') }}</span>

        <p class="text-caption text-text-secondary">
            {{ t('Page :current of :last', { current: currentPage, last: lastPage }) }}
        </p>

        <Link
            v-if="hasNext"
            :href="urlForPage(currentPage + 1)"
            :class="linkClasses"
            preserve-scroll
        >
            {{ t('Next') }}
        </Link>
        <span v-else :class="disabledClasses">{{ t('Next') }}</span>
    </nav>
</template>
