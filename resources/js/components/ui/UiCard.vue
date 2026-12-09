<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { cn } from '@/lib/utils';

/**
 * A surface. Given an `href` it becomes one large link, which is what the
 * catalogue cards need: the whole card is the target, so there is no small
 * link to aim at.
 */
const props = withDefaults(
    defineProps<{ href?: string; padded?: boolean }>(),
    { padded: true },
);

const classes = computed(() =>
    cn(
        'block rounded-r12 border border-border-default bg-bg-surface shadow-[0_1px_0_0_oklch(100%_0_0_/_3%)_inset]',
        props.padded && 'p-s16',
        props.href &&
            // The lift (transform) is the lead action; the shadow it casts
            // runs a touch longer so it settles after, the way a dropped
            // object's shadow catches up a beat behind the object itself.
            '[transition:transform_120ms_var(--ease-snap),border-color_120ms_var(--ease-snap),box-shadow_220ms_var(--ease-snap)] hover:-translate-y-0.5 hover:border-border-strong hover:shadow-[0_8px_20px_-8px_oklch(0%_0_0_/_50%)] focus-visible:ring-2 focus-visible:ring-text-link focus-visible:outline-none active:translate-y-0',
    ),
);
</script>

<template>
    <Link v-if="href" :href="href" :class="classes">
        <slot />
    </Link>

    <div v-else :class="classes">
        <slot />
    </div>
</template>
