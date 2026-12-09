<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { cn } from '@/lib/utils';

/**
 * The one button in the system. It renders as an Inertia link when it is
 * given an `href`, and as a real <button> otherwise, so a thing that
 * navigates is a link and a thing that acts is a button.
 */
const props = withDefaults(
    defineProps<{
        variant?: 'primary' | 'secondary' | 'ghost';
        size?: 'sm' | 'md';
        href?: string;
        type?: 'button' | 'submit';
        disabled?: boolean;
    }>(),
    { variant: 'primary', size: 'md', type: 'button', disabled: false },
);

const classes = computed(() =>
    cn(
        'inline-flex items-center justify-center gap-s8 rounded-r8 font-medium duration-120 transition-[transform,filter,border-color,color,background-color] focus-visible:ring-2 focus-visible:ring-text-link focus-visible:ring-offset-2 focus-visible:ring-offset-bg-page focus-visible:outline-none active:scale-95 disabled:pointer-events-none disabled:opacity-50',
        props.size === 'sm'
            ? 'min-h-9 px-s12 py-s8 text-caption-medium'
            : 'min-h-11 px-s16 py-s12 text-body-medium',
        {
            // The one call to action gets the anticipation: a small lift on
            // hover before the press settles it back down, so it is the
            // most alive thing on the page as well as the brightest.
            primary:
                'bg-action-primary-bg text-action-primary-text hover:-translate-y-px hover:scale-[1.02] hover:brightness-110',
            secondary:
                'border border-border-strong bg-bg-subtle text-text-primary hover:border-text-muted',
            ghost: 'text-text-secondary hover:text-text-primary',
        }[props.variant],
    ),
);
</script>

<template>
    <Link v-if="href" :href="href" :class="classes">
        <slot />
    </Link>

    <button v-else :type="type" :disabled="disabled" :class="classes">
        <slot />
    </button>
</template>
