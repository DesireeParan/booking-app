<script setup lang="ts">
import { computed } from 'vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiCard from '@/components/ui/UiCard.vue';
import {
    calendarDaysUntil,
    useTranslations,
} from '@/composables/useTranslations';
import type { MemberReservation } from '@/types/member';

/**
 * One reservation, as a card.
 *
 * A reservation answers a different question from a loan: not "when is this
 * due back" but "where am I in the queue, and by when must I collect it?".
 * A ready hold is the urgent state — a copy is sitting on the hold shelf
 * with the member's name on it and will go back if nobody comes — so that
 * is the state the card shouts, with its deadline spelled out.
 */
const props = defineProps<{ reservation: MemberReservation }>();

const emit = defineEmits<{ cancel: [id: number] }>();

const { t, formatDate, formatDateTime } = useTranslations();

const isReady = computed(() => props.reservation.status === 'ready');
const isWaiting = computed(() => props.reservation.status === 'waiting');

/** Only a live reservation has anything to cancel; the action refuses the rest. */
const isCancellable = computed(() => isReady.value || isWaiting.value);

/** Whole calendar days until a held copy goes back, on the library's clock. */
const daysToCollect = computed(() =>
    props.reservation.expires_at
        ? calendarDaysUntil(props.reservation.expires_at)
        : null,
);

const tone = computed(
    () =>
        ({
            ready: 'ok',
            waiting: 'info',
            fulfilled: 'off',
            cancelled: 'off',
            expired: 'off',
        })[props.reservation.status] as 'ok' | 'info' | 'off',
);

const statusLabel = computed(
    () =>
        ({
            ready: t('Ready to collect'),
            waiting: t('Waiting'),
            fulfilled: t('Collected'),
            cancelled: t('Cancelled'),
            expired: t('Expired'),
        })[props.reservation.status],
);

const stripeClass = computed(
    () =>
        ({
            ready: 'bg-status-ok-text',
            waiting: 'bg-status-info-text',
            fulfilled: 'bg-border-default',
            cancelled: 'bg-border-default',
            expired: 'bg-border-default',
        })[props.reservation.status],
);

/**
 * The one line that tells the member what to do next. A queue position is
 * only a number until it is said as a place in a line, and a deadline only
 * matters if it says how long is left.
 */
const callToAction = computed(() => {
    if (isReady.value && daysToCollect.value !== null) {
        if (daysToCollect.value <= 0) {
            return t('Collect today — the hold ends after today.');
        }

        if (daysToCollect.value === 1) {
            return t(
                'Collect by tomorrow, or the copy goes back on the shelf.',
            );
        }

        return t(
            'Collect within :count days, or the copy goes back on the shelf.',
            {
                count: daysToCollect.value,
            },
        );
    }

    if (isWaiting.value && props.reservation.queue_position !== null) {
        return props.reservation.queue_position === 1
            ? t('You are next in line. We will email you when a copy is free.')
            : t('You are number :position in the queue.', {
                  position: props.reservation.queue_position,
              });
    }

    return null;
});
</script>

<template>
    <UiCard :padded="false">
        <div class="flex">
            <span
                class="w-1 shrink-0 rounded-l-r12"
                :class="stripeClass"
                aria-hidden="true"
            />

            <div class="flex min-w-0 flex-1 flex-col gap-s12 p-s16">
                <div class="flex flex-wrap items-start gap-s12">
                    <div class="flex min-w-0 flex-1 flex-col gap-s4">
                        <h3 class="truncate text-subheading text-text-primary">
                            {{ reservation.title ?? t('Untitled') }}
                        </h3>
                        <p
                            v-if="reservation.category"
                            class="truncate text-body text-text-secondary"
                        >
                            {{ reservation.category }}
                        </p>
                    </div>

                    <div class="flex items-center gap-s8">
                        <!-- The queue position, as the design draws it: the
                             number itself, big enough to read at a glance,
                             rather than buried in a sentence. -->
                        <span
                            v-if="isWaiting && reservation.queue_position"
                            class="flex size-8 shrink-0 items-center justify-center rounded-full bg-bg-subtle text-body-strong text-text-primary"
                            :aria-label="
                                t('Number :position in the queue', {
                                    position: reservation.queue_position,
                                })
                            "
                        >
                            {{ reservation.queue_position }}
                        </span>

                        <UiBadge :tone="tone">{{ statusLabel }}</UiBadge>
                    </div>
                </div>

                <p
                    v-if="callToAction"
                    class="rounded-r8 px-s12 py-s8 text-caption-medium"
                    :class="
                        isReady
                            ? 'bg-status-ok-bg text-status-ok-text'
                            : 'bg-bg-subtle text-text-secondary'
                    "
                >
                    {{ callToAction }}
                </p>

                <dl
                    v-if="reservation.notified_at || reservation.expires_at"
                    class="grid grid-cols-2 gap-x-s16 gap-y-s8"
                >
                    <div
                        v-if="reservation.notified_at"
                        class="flex flex-col gap-s4"
                    >
                        <dt class="text-caption text-text-muted">
                            {{ t('You were told') }}
                        </dt>
                        <dd class="text-caption-medium text-text-secondary">
                            {{ formatDate(reservation.notified_at) }}
                        </dd>
                    </div>

                    <div
                        v-if="reservation.expires_at"
                        class="flex flex-col gap-s4"
                    >
                        <dt class="text-caption text-text-muted">
                            {{ t('Held until') }}
                        </dt>
                        <dd class="text-caption-medium text-text-primary">
                            {{ formatDateTime(reservation.expires_at) }}
                        </dd>
                    </div>
                </dl>

                <div v-if="isCancellable" class="flex flex-wrap gap-s12">
                    <UiButton
                        size="sm"
                        variant="secondary"
                        @click="emit('cancel', reservation.id)"
                    >
                        {{ t('Cancel') }}
                    </UiButton>
                </div>

                <slot name="footer" />
            </div>
        </div>
    </UiCard>
</template>
