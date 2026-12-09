<script setup lang="ts">
import UiCard from '@/components/ui/UiCard.vue';
import UiSkeleton from '@/components/ui/UiSkeleton.vue';

/**
 * Stands in for BookCard while a catalogue page is loading. It repeats
 * BookCard's own shape — monogram tile, copies count, title, byline,
 * availability bar, status line — so the grid holds still when the real
 * cards arrive instead of growing or shrinking into place.
 */
</script>

<template>
    <UiCard class="flex h-full flex-col gap-s12">
        <div class="flex items-start justify-between gap-s8">
            <UiSkeleton class="size-7" />
            <UiSkeleton class="h-3 w-10" />
        </div>

        <div class="flex flex-col gap-s8">
            <UiSkeleton class="h-4 w-4/5" />
            <UiSkeleton class="h-3 w-3/5" />
        </div>

        <div class="mt-auto flex flex-col gap-s8">
            <UiSkeleton class="h-[3px] w-full" rounded="full" />
            <UiSkeleton class="h-3 w-16" />
        </div>
    </UiCard>
</template>
