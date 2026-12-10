<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '@/lib/utils';

/**
 * A small status pill. Each tone is one of the status token pairs, so the
 * background and the text on it always come from the same pair and can
 * never be mixed into an unreadable combination.
 */
const props = withDefaults(
    defineProps<{ tone?: 'ok' | 'warn' | 'danger' | 'info' | 'off' }>(),
    { tone: 'off' },
);

const classes = computed(() =>
    cn(
        'inline-flex items-center rounded-full px-s8 py-s4 text-caption-medium whitespace-nowrap',
        {
            ok: 'bg-status-ok-bg text-status-ok-text',
            warn: 'bg-status-warn-bg text-status-warn-text',
            danger: 'bg-status-danger-bg text-status-danger-text',
            info: 'bg-status-info-bg text-status-info-text',
            off: 'bg-status-off-bg text-status-off-text',
        }[props.tone],
    ),
);
</script>

<template>
    <span :class="classes"><slot /></span>
</template>
