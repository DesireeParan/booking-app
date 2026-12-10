<script setup lang="ts">
import { computed } from 'vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import { useTranslations } from '@/composables/useTranslations';

/**
 * Says how many copies are free, from the counts alone.
 *
 * This is the only thing a guest is told about availability, and it is told
 * in counts because the copies themselves are staff information.
 */
const props = defineProps<{ available: number; total: number }>();

const { t } = useTranslations();

const tone = computed(() => (props.available > 0 ? 'ok' : 'off'));

const label = computed(() =>
    props.available > 0
        ? t(':available of :total available', {
              available: props.available,
              total: props.total,
          })
        : t('All copies on loan'),
);
</script>

<template>
    <UiBadge :tone="tone">{{ label }}</UiBadge>
</template>
