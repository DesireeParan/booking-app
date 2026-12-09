<script setup lang="ts">
/**
 * One shimmering block. Every loading skeleton in the app is built from
 * this, so a placeholder always reads as "loading" rather than as an
 * empty box — the shimmer is what tells the two apart.
 */
withDefaults(defineProps<{ rounded?: 'r4' | 'r8' | 'r12' | 'full' }>(), {
    rounded: 'r8',
});

const roundedClasses = {
    r4: 'rounded-r4',
    r8: 'rounded-r8',
    r12: 'rounded-r12',
    full: 'rounded-full',
};
</script>

<template>
    <span
        class="animate-shimmer block overflow-hidden bg-bg-subtle"
        :class="roundedClasses[rounded]"
        aria-hidden="true"
    />
</template>
