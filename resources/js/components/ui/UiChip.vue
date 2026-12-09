<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '@/lib/utils';

/**
 * A filter chip, as the catalogue frame draws them: a rounded pill carrying
 * a coloured dot, a label and the number of titles behind it.
 *
 * The dot colour is passed in rather than derived, so the palette stays a
 * decision of the page that owns the list.
 */
const props = withDefaults(
    defineProps<{
        active?: boolean;
        count?: number | null;
        dotClass?: string | null;
    }>(),
    { active: false, count: null, dotClass: null },
);

const classes = computed(() =>
    cn(
        'inline-flex min-h-9 items-center gap-s8 rounded-full px-s12 py-s4 text-caption-medium duration-120 transition-[transform,background-color,border-color,color] hover:scale-[1.03] active:scale-95',
        props.active
            ? 'bg-action-primary-bg text-action-primary-text shadow-[0_4px_12px_-4px_oklch(80%_0.14_85_/_40%)]'
            : 'border border-border-default text-text-secondary hover:border-border-strong hover:text-text-primary',
    ),
);
</script>

<template>
    <button type="button" :class="classes" :aria-pressed="active">
        <span
            v-if="dotClass && !active"
            class="size-1.5 rounded-full"
            :class="dotClass"
            aria-hidden="true"
        />
        <span><slot /></span>
        <span
            v-if="count !== null"
            :class="active ? 'text-action-primary-text/70' : 'text-text-muted'"
        >
            {{ count }}
        </span>
    </button>
</template>
