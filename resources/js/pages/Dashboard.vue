<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import LoanCard from '@/components/LoanCard.vue';
import ReservationCard from '@/components/ReservationCard.vue';
import UiButton from '@/components/ui/UiButton.vue';
import { useTranslations } from '@/composables/useTranslations';
import MemberLayout from '@/layouts/MemberLayout.vue';
import { index as books } from '@/routes/books';
import { index as myLoans } from '@/routes/my/loans';
import { index as myReservations } from '@/routes/my/reservations';
import type { User } from '@/types/auth';
import type { MemberLoan, MemberReservation } from '@/types/member';

/**
 * The member's own front page.
 *
 * It answers "is there anything I need to do about the library today?" and
 * then gets out of the way. Each list is the first few rows only; the whole
 * of each lives on its own page, and the link to it is next to the heading
 * rather than hidden at the bottom.
 *
 * The counts come from the server and cover the whole account, while the
 * cards below them are a preview — so the strip can say five loans while
 * showing three, and neither number is wrong.
 */
const props = defineProps<{
    loans: { data: MemberLoan[] };
    reservations: { data: MemberReservation[] };
    summary: {
        on_loan: number;
        overdue: number;
        ready: number;
        waiting: number;
        fines_owed: string;
    };
}>();

const { t } = useTranslations();

const page = usePage<{
    auth: { user: User };
    flash: { success: string | null };
}>();

/** The member's first name, which is what a greeting should use. */
const firstName = computed(() => page.props.auth.user.name.split(' ')[0]);

const finesOwed = computed(() => Number(props.summary.fines_owed));

/**
 * The one line under the greeting. It leads with whatever is most pressing,
 * so the member reads the thing that matters first rather than a fixed
 * sentence that happens to be true.
 */
const headline = computed(() => {
    if (props.summary.overdue > 0) {
        return t('You have :count books overdue. Please return them.', {
            count: props.summary.overdue,
        });
    }

    if (props.summary.ready > 0) {
        return t('A book you reserved is ready to collect.');
    }

    if (props.summary.on_loan > 0) {
        return t('You have :count books out on loan.', {
            count: props.summary.on_loan,
        });
    }

    return t('Nothing is out at the moment. The shelves are waiting.');
});

/**
 * The four tiles. Each is drawn only as loud as it needs to be: a count of
 * zero overdue books is not an alarm, and a count above zero is.
 */
type Tile = {
    key: string;
    label: string;
    value: string;
    /** Something is wrong and the member should act: drawn in the danger pair. */
    alarming: boolean;
    /** Something good is waiting: drawn in the ok pair. */
    highlight: boolean;
    href: string;
};

const tiles = computed<Tile[]>(() => [
    {
        key: 'on_loan',
        label: t('On loan'),
        value: String(props.summary.on_loan),
        alarming: false,
        highlight: false,
        href: myLoans.url(),
    },
    {
        key: 'overdue',
        label: t('Overdue'),
        value: String(props.summary.overdue),
        alarming: props.summary.overdue > 0,
        highlight: false,
        href: myLoans.url({ query: { status: 'overdue' } }),
    },
    {
        key: 'ready',
        label: t('Ready to collect'),
        value: String(props.summary.ready),
        alarming: false,
        highlight: props.summary.ready > 0,
        href: myReservations.url(),
    },
    {
        key: 'fines',
        label: t('Fines owed'),
        value: `₱${finesOwed.value.toFixed(2)}`,
        alarming: finesOwed.value > 0,
        highlight: false,
        href: myLoans.url(),
    },
]);
</script>

<template>
    <MemberLayout current="overview">
        <Head :title="t('Overview')" />

        <div class="flex flex-col gap-s32">
            <div class="flex flex-col gap-s4">
                <h1 class="text-heading text-text-primary sm:text-title">
                    {{ t('Welcome back, :name', { name: firstName }) }}
                </h1>
                <p class="text-body text-text-secondary">{{ headline }}</p>
            </div>

            <p
                v-if="page.props.flash.success"
                class="animate-pop-in rounded-r8 bg-status-ok-bg px-s16 py-s12 text-body-medium text-status-ok-text"
                role="status"
            >
                {{ page.props.flash.success }}
            </p>

            <!-- The standing, in four numbers. Each tile is a link to the
                 list behind it, so a number that worries a member is also
                 the way to do something about it. -->
            <div class="grid grid-cols-2 gap-s12 lg:grid-cols-4">
                <Link
                    v-for="tile in tiles"
                    :key="tile.key"
                    :href="tile.href"
                    class="flex flex-col gap-s4 rounded-r12 border p-s16 transition-[transform,border-color] duration-120 hover:-translate-y-0.5 focus-visible:ring-2 focus-visible:ring-text-link focus-visible:outline-none"
                    :class="
                        tile.alarming
                            ? 'border-status-danger-text/40 bg-status-danger-bg'
                            : tile.highlight
                              ? 'border-status-ok-text/40 bg-status-ok-bg'
                              : 'border-border-default bg-bg-surface hover:border-border-strong'
                    "
                >
                    <span
                        class="text-caption"
                        :class="
                            tile.alarming
                                ? 'text-status-danger-text'
                                : tile.highlight
                                  ? 'text-status-ok-text'
                                  : 'text-text-muted'
                        "
                    >
                        {{ tile.label }}
                    </span>
                    <span
                        class="text-title"
                        :class="
                            tile.alarming
                                ? 'text-status-danger-text'
                                : tile.highlight
                                  ? 'text-status-ok-text'
                                  : 'text-text-primary'
                        "
                    >
                        {{ tile.value }}
                    </span>
                </Link>
            </div>

            <!-- Due next. The soonest-due loans, which is where a member
                 looks to find out what to carry back tomorrow. -->
            <section class="flex flex-col gap-s16">
                <div class="flex flex-wrap items-center gap-s12">
                    <h2 class="text-subheading text-text-primary">
                        {{ t('Due next') }}
                    </h2>
                    <UiButton
                        variant="ghost"
                        size="sm"
                        class="ml-auto"
                        :href="myLoans.url()"
                    >
                        {{ t('All my loans') }}
                    </UiButton>
                </div>

                <div v-if="loans.data.length > 0" class="flex flex-col gap-s12">
                    <!-- The dashboard previews loans; renewing is done on the
                         loans page, where the refusal has room to be read. -->
                    <LoanCard
                        v-for="loan in loans.data"
                        :key="loan.id"
                        :loan="loan"
                    />
                </div>

                <div
                    v-else
                    class="flex flex-col items-start gap-s12 rounded-r12 border border-dashed border-border-default bg-bg-surface/50 p-s24"
                >
                    <p class="text-body text-text-secondary">
                        {{ t('Nothing is out at the moment.') }}
                    </p>
                    <UiButton size="sm" :href="books.url()">
                        {{ t('Browse catalogue') }}
                    </UiButton>
                </div>
            </section>

            <!-- Holds. Only the live ones, because a finished reservation is
                 nothing the member has to act on. -->
            <section class="flex flex-col gap-s16">
                <div class="flex flex-wrap items-center gap-s12">
                    <h2 class="text-subheading text-text-primary">
                        {{ t('Your holds') }}
                    </h2>
                    <UiButton
                        variant="ghost"
                        size="sm"
                        class="ml-auto"
                        :href="myReservations.url()"
                    >
                        {{ t('All my reservations') }}
                    </UiButton>
                </div>

                <div
                    v-if="reservations.data.length > 0"
                    class="flex flex-col gap-s12"
                >
                    <ReservationCard
                        v-for="reservation in reservations.data"
                        :key="reservation.id"
                        :reservation="reservation"
                    />
                </div>

                <div
                    v-else
                    class="flex flex-col items-start gap-s12 rounded-r12 border border-dashed border-border-default bg-bg-surface/50 p-s24"
                >
                    <p class="text-body text-text-secondary">
                        {{ t('Nothing is on hold for you right now.') }}
                    </p>
                    <p class="text-caption text-text-muted">
                        {{
                            t(
                                'Reserve a book when every copy is out, and we will hold the next one for you.',
                            )
                        }}
                    </p>
                </div>
            </section>
        </div>
    </MemberLayout>
</template>
