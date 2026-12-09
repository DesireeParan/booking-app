<script setup lang="ts">
import { computed } from 'vue';
import AvailabilityBar from '@/components/AvailabilityBar.vue';
import UiCard from '@/components/ui/UiCard.vue';
import { useTranslations } from '@/composables/useTranslations';
import { show } from '@/routes/books';
import type { PublicBook } from '@/types/catalogue';

/**
 * One book in the catalogue grid.
 *
 * The layout follows the catalogue frame in the design: a monogram tile and
 * the copies count on the top row, then the title, then one muted line of
 * author and category, then the availability bar and its status line.
 *
 * Two things in that frame are deliberately absent here. The card in the
 * design carries each copy's barcode and a toggle to take it off the shelf;
 * both are staff controls, and this card is what an anonymous visitor sees.
 * It is typed against PublicBook, which has no copies to read a barcode from.
 */
const props = defineProps<{ book: PublicBook }>();

const { t } = useTranslations();

/**
 * The letter in the cover tile. The design shows one capital per title.
 */
const monogram = computed(() => {
    const letter = [...props.book.title.trim()][0] ?? '';

    return letter.toLocaleUpperCase();
});

const byline = computed(() => {
    const author =
        props.book.authors.length > 0
            ? props.book.authors.join(', ')
            : t('Author unknown');

    return props.book.category ? `${author} · ${props.book.category}` : author;
});

const copies = computed(() =>
    props.book.copies_count === 1
        ? t(':count copy', { count: props.book.copies_count })
        : t(':count copies', { count: props.book.copies_count }),
);

const isOut = computed(() => props.book.available_copies_count === 0);

const status = computed(() =>
    isOut.value
        ? t('All out')
        : t(':count on shelf', { count: props.book.available_copies_count }),
);
</script>

<template>
    <UiCard :href="show.url(book.id)" class="flex h-full flex-col gap-s12">
        <div class="flex items-start justify-between gap-s8">
            <span
                class="flex size-7 items-center justify-center rounded-r8 border border-border-default bg-bg-subtle text-caption-medium text-text-secondary"
                aria-hidden="true"
            >
                {{ monogram }}
            </span>
            <span class="text-caption text-text-secondary">{{ copies }}</span>
        </div>

        <div class="flex flex-col gap-s4">
            <h3 class="text-body-strong text-text-primary">{{ book.title }}</h3>
            <p class="text-caption text-text-muted">{{ byline }}</p>
        </div>

        <div class="mt-auto flex flex-col gap-s8">
            <AvailabilityBar
                :available="book.available_copies_count"
                :total="book.copies_count"
            />
            <p
                class="text-caption"
                :class="
                    isOut ? 'text-status-danger-text' : 'text-text-secondary'
                "
            >
                {{ status }}
            </p>
        </div>
    </UiCard>
</template>
