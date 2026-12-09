<script setup lang="ts">
import { useId } from 'vue';

/**
 * A labelled text input. The label is always rendered and tied to the input
 * by id, so the field is announced to a screen reader; `labelHidden` moves
 * it out of sight without removing it, for the search box whose purpose is
 * already clear from its placeholder.
 */
withDefaults(
    defineProps<{
        label: string;
        type?: string;
        name?: string;
        placeholder?: string;
        labelHidden?: boolean;
        error?: string;
    }>(),
    { type: 'text', labelHidden: false },
);

const model = defineModel<string>({ default: '' });

const id = useId();
</script>

<template>
    <div class="flex flex-col gap-s8">
        <label
            :for="id"
            :class="
                labelHidden
                    ? 'sr-only'
                    : 'text-caption-medium text-text-secondary'
            "
        >
            {{ label }}
        </label>

        <input
            :id="id"
            v-model="model"
            :type="type"
            :name="name"
            :placeholder="placeholder"
            class="rounded-r8 border border-border-default bg-bg-subtle px-s12 py-s12 text-body text-text-primary duration-120 transition-[border-color,box-shadow] placeholder:text-text-muted focus:border-border-strong focus:ring-1 focus:ring-text-link focus:outline-none"
        />

        <p v-if="error" class="text-caption text-status-danger-text">
            {{ error }}
        </p>
    </div>
</template>
