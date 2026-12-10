<script setup lang="ts">
import { computed } from 'vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiCard from '@/components/ui/UiCard.vue';
import {
    calendarDaysUntil,
    useTranslations,
} from '@/composables/useTranslations';
import type { MemberLoan } from '@/types/member';

/**
 * One loan, as a card.
 *
 * The card is built around the one question a member actually opens this
 * page to ask: *when do I have to bring this back, and can I keep it
 * longer?* So the due date is the loudest thing on it after the title, and
 * the renew button sits directly under the answer.
 *
 * Every judgement shown here was made by the server. `is_overdue`,
 * `can_renew` and `renewal_refusal` are read, never recomputed: the refusal
 * text is the same sentence the action itself would raise, so the reason
 * shown before a click matches the reason after one.
 */
const props = defineProps<{ loan: MemberLoan }>();

const emit = defineEmits<{ renew: [id: number] }>();

const { t, formatDate } = useTranslations();

const isReturned = computed(() => props.loan.returned_at !== null);

/**
 * Whole calendar days until the due date, on the library's clock. Only
 * meaningful while the book is still out.
 */
const daysLeft = computed(() => calendarDaysUntil(props.loan.due_at));

/**
 * The card's state, which drives both the badge and the accent stripe.
 *
 * "due-soon" is the day before and the day of: the window where a member
 * can still do something about it without being late.
 */
const state = computed<'returned' | 'overdue' | 'due-soon' | 'on-time'>(() => {
    if (isReturned.value) {
        return 'returned';
    }

    if (props.loan.is_overdue) {
        return 'overdue';
    }

    return daysLeft.value <= 1 ? 'due-soon' : 'on-time';
});

const tone = computed(
    () =>
        ({
            returned: 'off',
            overdue: 'danger',
            'due-soon': 'warn',
            'on-time': 'ok',
        })[state.value] as 'off' | 'danger' | 'warn' | 'ok',
);

/** The badge's words: the status in the fewest that still say it. */
const statusLabel = computed(() => {
    if (isReturned.value) {
        return t('Returned');
    }

    if (props.loan.is_overdue) {
        return t(':count days overdue', { count: props.loan.days_overdue });
    }

    if (daysLeft.value === 0) {
        return t('Due today');
    }

    if (daysLeft.value === 1) {
        return t('Due tomorrow');
    }

    return t('Due in :count days', { count: daysLeft.value });
});

/**
 * The stripe down the left edge. Colour alone never carries the status —
 * the badge says it in words — so this is reinforcement, not the message.
 */
const stripeClass = computed(
    () =>
        ({
            returned: 'bg-border-default',
            overdue: 'bg-status-danger-text',
            'due-soon': 'bg-status-warn-text',
            'on-time': 'bg-status-ok-text',
        })[state.value],
);

const byline = computed(() =>
    props.loan.authors.length > 0
        ? props.loan.authors.join(', ')
        : t('Author unknown'),
);

/** An unpaid fine is the one thing on the card that outranks the due date. */
const unpaidFine = computed(() =>
    props.loan.fine && !props.loan.fine.paid ? props.loan.fine : null,
);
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
                            {{ loan.title ?? t('Untitled') }}
                        </h3>
                        <p class="truncate text-body text-text-secondary">
                            {{ byline }}
                        </p>
                    </div>

                    <UiBadge :tone="tone">{{ statusLabel }}</UiBadge>
                </div>

                <!-- The facts, as a definition list: each label sits above
                     the value it names, so the row reads in columns on a
                     wide screen and stacks without reordering on a narrow
                     one. -->
                <dl class="grid grid-cols-2 gap-x-s16 gap-y-s8 sm:grid-cols-4">
                    <div class="flex flex-col gap-s4">
                        <dt class="text-caption text-text-muted">
                            {{ t('Borrowed') }}
                        </dt>
                        <dd class="text-caption-medium text-text-secondary">
                            {{ formatDate(loan.borrowed_at) }}
                        </dd>
                    </div>

                    <div class="flex flex-col gap-s4">
                        <dt class="text-caption text-text-muted">
                            {{ isReturned ? t('Was due') : t('Due date') }}
                        </dt>
                        <dd
                            class="text-caption-medium"
                            :class="
                                state === 'overdue'
                                    ? 'text-status-danger-text'
                                    : 'text-text-primary'
                            "
                        >
                            {{ formatDate(loan.due_at) }}
                        </dd>
                    </div>

                    <div v-if="isReturned" class="flex flex-col gap-s4">
                        <dt class="text-caption text-text-muted">
                            {{ t('Returned on') }}
                        </dt>
                        <dd class="text-caption-medium text-text-secondary">
                            {{ formatDate(loan.returned_at) }}
                        </dd>
                    </div>

                    <div v-else class="flex flex-col gap-s4">
                        <dt class="text-caption text-text-muted">
                            {{ t('Renewals') }}
                        </dt>
                        <dd class="text-caption-medium text-text-secondary">
                            {{ loan.renewals }}
                        </dd>
                    </div>

                    <div class="flex flex-col gap-s4">
                        <dt class="text-caption text-text-muted">
                            {{ t('Barcode') }}
                        </dt>
                        <dd
                            class="truncate font-mono text-caption-medium text-text-secondary"
                        >
                            {{ loan.barcode }}
                        </dd>
                    </div>
                </dl>

                <!-- A fine is money owed, so it is stated plainly rather
                     than left to a colour on the due date. -->
                <p
                    v-if="unpaidFine"
                    class="rounded-r8 bg-status-danger-bg px-s12 py-s8 text-caption-medium text-status-danger-text"
                >
                    {{
                        t('Fine owed: ₱:amount', { amount: unpaidFine.amount })
                    }}
                    ·
                    {{ t('Payable at the desk.') }}
                </p>

                <div
                    v-if="!isReturned"
                    class="flex flex-wrap items-center gap-s12"
                >
                    <UiButton
                        size="sm"
                        :variant="loan.can_renew ? 'primary' : 'secondary'"
                        :disabled="!loan.can_renew"
                        @click="emit('renew', loan.id)"
                    >
                        {{ t('Renew') }}
                    </UiButton>

                    <!-- Why the button is off, in the server's own words. A
                         disabled control with no reason beside it is the
                         thing members write in about. -->
                    <p
                        v-if="!loan.can_renew && loan.renewal_refusal"
                        class="min-w-0 flex-1 text-caption text-text-muted"
                    >
                        {{ loan.renewal_refusal }}
                    </p>
                </div>

                <slot name="footer" />
            </div>
        </div>
    </UiCard>
</template>
