<script setup lang="ts">
import { computed } from 'vue';

/**
 * The thin bar across a catalogue card that shows, at a glance, how much of
 * a title is on the shelf.
 *
 * It is drawn from the two counts and nothing else. The colour carries the
 * same meaning as the status text beneath it: green when most copies are in,
 * amber when the title is running down, red when every copy is out.
 */
const props = defineProps<{ available: number; total: number }>();

const ratio = computed(() =>
    props.total > 0 ? props.available / props.total : 0,
);

const tone = computed(() => {
    if (props.available === 0) {
        return 'bg-status-danger-text';
    }

    return ratio.value >= 0.5 ? 'bg-status-ok-text' : 'bg-status-warn-text';
});

// An empty title would otherwise draw a full-width track with nothing in it,
// which reads as "all out" rather than "none owned".
const width = computed(() => `${Math.round(ratio.value * 100)}%`);
</script>

<template>
    <div
        class="h-[3px] w-full overflow-hidden rounded-full bg-status-danger-text/35"
        role="presentation"
    >
        <div
            class="h-full rounded-full transition-[width] duration-500 ease-out"
            :class="tone"
            :style="{ width }"
        />
    </div>
</template>
