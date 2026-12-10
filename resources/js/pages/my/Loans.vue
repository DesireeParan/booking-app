<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import LoanCard from '@/components/LoanCard.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiChip from '@/components/ui/UiChip.vue';
import UiPagination from '@/components/ui/UiPagination.vue';
import { useTranslations } from '@/composables/useTranslations';
import MemberLayout from '@/layouts/MemberLayout.vue';
import { index as books } from '@/routes/books';
import { index as myLoans, renew } from '@/routes/my/loans';
import type { Paginated } from '@/types/catalogue';
import type { LoanFilters, MemberLoan } from '@/types/member';

/**
 * The member's own loans.
 *
 * The page is ordered by urgency rather than by date alone: the server puts
 * what is still out before what is back, and the card itself makes an
 * overdue loan unmistakable. The summary strip across the top exists so a
 * member who opens the page on a phone learns the one thing that might need
 * acting on today without scrolling the list.
 *
 * `can_renew` and `renewal_refusal` come from the server, which asks the
 * same RenewLoan action a click would run, so the button is never offered
 * or refused on a guess made here.
 */
const props = defineProps<{
    loans: Paginated<MemberLoan>;
    filters: LoanFilters;
}>();

const { t } = useTranslations();

const page = usePage<{ flash: { success: string | null } }>();

const form = useForm({});

/** Which loan the last refusal belongs to, so it shows on that card alone. */
const refusedLoanId = ref<number | null>(null);

/** The refusal comes back as a validation error named `loan`. */
const refusal = computed(
    () => (form.errors as Record<string, string | undefined>).loan,
);

function renewLoan(loanId: number) {
    refusedLoanId.value = null;

    form.post(renew.url(loanId), {
        preserveScroll: true,
        onError: () => {
            refusedLoanId.value = loanId;
        },
    });
}

/**
 * The filters, shown the instant they are clicked rather than after the
 * round trip, the way the catalogue does it: the chip is the control the
 * member just pressed, so it should not wait on the server to look pressed.
 */
const pendingStatus = ref<LoanFilters['status'] | undefined>(undefined);

const activeStatus = computed(() =>
    pendingStatus.value === undefined
        ? props.filters.status
        : pendingStatus.value,
);

function filterBy(status: LoanFilters['status']) {
    pendingStatus.value = status;

    router.get(
        myLoans.url({ query: { status } }),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => (pendingStatus.value = undefined),
        },
    );
}

const statusFilters = computed(() => [
    { value: null, label: t('All') },
    { value: 'active' as const, label: t('Still out') },
    { value: 'overdue' as const, label: t('Overdue') },
    { value: 'returned' as const, label: t('Returned') },
]);

/**
 * The counts in the summary strip are drawn from the page in hand, so they
 * describe what is on screen and never claim to be an account-wide total
 * the server did not send.
 */
const onThisPage = computed(() => props.loans.data);

const overdueCount = computed(
    () => onThisPage.value.filter((loan) => loan.is_overdue).length,
);

const outCount = computed(
    () => onThisPage.value.filter((loan) => loan.returned_at === null).length,
);

const renewableCount = computed(
    () =>
        onThisPage.value.filter(
            (loan) => loan.returned_at === null && loan.can_renew,
        ).length,
);

/** What money is owed on this page, summed from the unpaid fines on it. */
const finesOwed = computed(() =>
    onThisPage.value
        .filter((loan) => loan.fine && !loan.fine.paid)
        .reduce((total, loan) => total + Number(loan.fine?.amount ?? 0), 0),
);

/** The empty state's wording depends on why the list is empty. */
const emptyMessage = computed(() => {
    const messages: Record<string, string> = {
        active: t('Nothing is out at the moment.'),
        overdue: t('Nothing is overdue. Well done.'),
        returned: t('Nothing has been returned yet.'),
    };

    return activeStatus.value === null
        ? t('You have not borrowed anything yet.')
        : messages[activeStatus.value];
});
</script>

<template>
    <MemberLayout current="loans">
        <Head :title="t('My loans')" />

        <div class="flex flex-col gap-s24">
            <div class="flex flex-col gap-s4">
                <h1 class="text-heading text-text-primary sm:text-title">
                    {{ t('My loans') }}
                </h1>
                <p class="text-body text-text-secondary">
                    {{ t('Due dates are read on library time (Manila).') }}
                </p>
            </div>

            <!-- The flash message from a renewal that went through. -->
            <p
                v-if="page.props.flash.success"
                class="animate-pop-in rounded-r8 bg-status-ok-bg px-s16 py-s12 text-body-medium text-status-ok-text"
                role="status"
            >
                {{ page.props.flash.success }}
            </p>

            <!-- The summary strip: what, if anything, needs doing today.
                 It is drawn only when there is something to summarise, so
                 an empty account is not handed four zeroes to read. -->
            <div
                v-if="onThisPage.length > 0"
                class="grid grid-cols-2 gap-s12 sm:grid-cols-4"
            >
                <div
                    class="flex flex-col gap-s4 rounded-r12 border border-border-default bg-bg-surface p-s16"
                >
                    <span class="text-caption text-text-muted">
                        {{ t('Still out') }}
                    </span>
                    <span class="text-heading text-text-primary">
                        {{ outCount }}
                    </span>
                </div>

                <div
                    class="flex flex-col gap-s4 rounded-r12 border p-s16"
                    :class="
                        overdueCount > 0
                            ? 'border-status-danger-text/40 bg-status-danger-bg'
                            : 'border-border-default bg-bg-surface'
                    "
                >
                    <span
                        class="text-caption"
                        :class="
                            overdueCount > 0
                                ? 'text-status-danger-text'
                                : 'text-text-muted'
                        "
                    >
                        {{ t('Overdue') }}
                    </span>
                    <span
                        class="text-heading"
                        :class="
                            overdueCount > 0
                                ? 'text-status-danger-text'
                                : 'text-text-primary'
                        "
                    >
                        {{ overdueCount }}
                    </span>
                </div>

                <div
                    class="flex flex-col gap-s4 rounded-r12 border border-border-default bg-bg-surface p-s16"
                >
                    <span class="text-caption text-text-muted">
                        {{ t('Can be renewed') }}
                    </span>
                    <span class="text-heading text-text-primary">
                        {{ renewableCount }}
                    </span>
                </div>

                <div
                    class="flex flex-col gap-s4 rounded-r12 border p-s16"
                    :class="
                        finesOwed > 0
                            ? 'border-status-warn-text/40 bg-status-warn-bg'
                            : 'border-border-default bg-bg-surface'
                    "
                >
                    <span
                        class="text-caption"
                        :class="
                            finesOwed > 0
                                ? 'text-status-warn-text'
                                : 'text-text-muted'
                        "
                    >
                        {{ t('Fines owed') }}
                    </span>
                    <span
                        class="text-heading"
                        :class="
                            finesOwed > 0
                                ? 'text-status-warn-text'
                                : 'text-text-primary'
                        "
                    >
                        ₱{{ finesOwed.toFixed(2) }}
                    </span>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-s8">
                <UiChip
                    v-for="filter in statusFilters"
                    :key="filter.label"
                    :active="activeStatus === filter.value"
                    @click="filterBy(filter.value)"
                >
                    {{ filter.label }}
                </UiChip>

                <span class="ml-auto text-caption text-text-muted">
                    {{ t(':count loans', { count: loans.meta.total }) }}
                </span>
            </div>

            <div v-if="loans.data.length > 0" class="flex flex-col gap-s12">
                <LoanCard
                    v-for="loan in loans.data"
                    :key="loan.id"
                    :loan="loan"
                    @renew="renewLoan"
                >
                    <template #footer>
                        <!-- A refusal raised by the click itself, shown on
                             the card it was raised for. -->
                        <p
                            v-if="refusedLoanId === loan.id && refusal"
                            class="animate-pop-in rounded-r8 bg-status-danger-bg px-s12 py-s8 text-caption-medium text-status-danger-text"
                            role="alert"
                        >
                            {{ refusal }}
                        </p>
                    </template>
                </LoanCard>
            </div>

            <!-- The empty state offers the way out of it: a member with no
                 loans wants the catalogue, not an apology. -->
            <div
                v-else
                class="flex flex-col items-start gap-s12 rounded-r12 border border-dashed border-border-default bg-bg-surface/50 p-s32"
            >
                <p class="text-body text-text-secondary">
                    {{ emptyMessage }}
                </p>
                <UiButton size="sm" :href="books.url()">
                    {{ t('Browse catalogue') }}
                </UiButton>
            </div>

            <UiPagination
                :current-page="loans.meta.current_page"
                :last-page="loans.meta.last_page"
                :query="{ status: filters.status }"
                :route="(options) => myLoans.url(options)"
            />
        </div>
    </MemberLayout>
</template>
