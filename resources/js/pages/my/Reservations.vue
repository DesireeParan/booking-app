<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ReservationCard from '@/components/ReservationCard.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiChip from '@/components/ui/UiChip.vue';
import UiPagination from '@/components/ui/UiPagination.vue';
import { useTranslations } from '@/composables/useTranslations';
import MemberLayout from '@/layouts/MemberLayout.vue';
import { index as books } from '@/routes/books';
import { destroy, index as myReservations } from '@/routes/my/reservations';
import type { Paginated } from '@/types/catalogue';
import type { MemberReservation, ReservationFilters } from '@/types/member';

/**
 * The member's own reservations.
 *
 * By default the page shows only what is still live — waiting and ready —
 * because a finished reservation is history and the live ones are the ones
 * that can still be acted on. "Everything" widens it, and that is the only
 * filter the server accepts.
 *
 * Anything ready to collect is lifted to its own band at the top: it is the
 * only state on this page with a deadline attached, and a member who misses
 * it loses the copy to the next person in the queue.
 */
const props = defineProps<{
    reservations: Paginated<MemberReservation>;
    filters: ReservationFilters;
}>();

const { t } = useTranslations();

const page = usePage<{ flash: { success: string | null } }>();

const cancelForm = useForm({});

/**
 * A refusal from CancelReservation arrives as a validation error named
 * `reservation`; success arrives as a flash message. The refusal is kept
 * against the card it was raised for, so a long list does not show it
 * somewhere the member was not looking.
 */
const refusedId = ref<number | null>(null);

const refusal = computed(
    () => (cancelForm.errors as Record<string, string | undefined>).reservation,
);

function cancel(id: number) {
    refusedId.value = null;

    cancelForm.delete(destroy.url(id), {
        preserveScroll: true,
        onError: () => {
            refusedId.value = id;
        },
    });
}

/** The chosen filter, shown the instant it is clicked. */
const pendingStatus = ref<ReservationFilters['status'] | undefined>(undefined);

const activeStatus = computed(() =>
    pendingStatus.value === undefined
        ? props.filters.status
        : pendingStatus.value,
);

function filterBy(status: ReservationFilters['status']) {
    pendingStatus.value = status;

    router.get(
        myReservations.url({ query: { status } }),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => (pendingStatus.value = undefined),
        },
    );
}

/**
 * Ready first, then the rest in the order the server sent them. Only the
 * display order is decided here; which reservations exist, and what state
 * each is in, stays the server's answer.
 */
const readyToCollect = computed(() =>
    props.reservations.data.filter(
        (reservation) => reservation.status === 'ready',
    ),
);

const rest = computed(() =>
    props.reservations.data.filter(
        (reservation) => reservation.status !== 'ready',
    ),
);

const emptyMessage = computed(() =>
    activeStatus.value === 'all'
        ? t('You have never reserved anything.')
        : t('Nothing is on hold for you right now.'),
);
</script>

<template>
    <MemberLayout current="reservations">
        <Head :title="t('My reservations')" />

        <div class="flex flex-col gap-s24">
            <div class="flex flex-col gap-s4">
                <h1 class="text-heading text-text-primary sm:text-title">
                    {{ t('My reservations') }}
                </h1>
                <p class="text-body text-text-secondary">
                    {{
                        t(
                            'We email you when a copy is ready. Collection deadlines are library time (Manila).',
                        )
                    }}
                </p>
            </div>

            <p
                v-if="page.props.flash.success"
                class="animate-pop-in rounded-r8 bg-status-ok-bg px-s16 py-s12 text-body-medium text-status-ok-text"
                role="status"
            >
                {{ page.props.flash.success }}
            </p>

            <!-- A refusal that belongs to no card on screen — the row it was
                 raised for has already gone from the list — still has to be
                 said somewhere. -->
            <p
                v-if="
                    refusal &&
                    !reservations.data.some(
                        (reservation) => reservation.id === refusedId,
                    )
                "
                class="animate-pop-in rounded-r8 bg-status-danger-bg px-s16 py-s12 text-body-medium text-status-danger-text"
                role="alert"
            >
                {{ refusal }}
            </p>

            <div class="flex flex-wrap items-center gap-s8">
                <UiChip
                    :active="activeStatus !== 'all'"
                    @click="filterBy(null)"
                >
                    {{ t('Still live') }}
                </UiChip>
                <UiChip
                    :active="activeStatus === 'all'"
                    @click="filterBy('all')"
                >
                    {{ t('Everything') }}
                </UiChip>

                <span class="ml-auto text-caption text-text-muted">
                    {{
                        t(':count reservations', {
                            count: reservations.meta.total,
                        })
                    }}
                </span>
            </div>

            <!-- Ready to collect: the one state with a clock running on it. -->
            <section
                v-if="readyToCollect.length > 0"
                class="flex flex-col gap-s12"
            >
                <h2 class="text-subheading text-text-primary">
                    {{ t('Ready to collect') }}
                </h2>

                <ReservationCard
                    v-for="reservation in readyToCollect"
                    :key="reservation.id"
                    :reservation="reservation"
                    @cancel="cancel"
                >
                    <template #footer>
                        <p
                            v-if="refusedId === reservation.id && refusal"
                            class="animate-pop-in rounded-r8 bg-status-danger-bg px-s12 py-s8 text-caption-medium text-status-danger-text"
                            role="alert"
                        >
                            {{ refusal }}
                        </p>
                    </template>
                </ReservationCard>
            </section>

            <section v-if="rest.length > 0" class="flex flex-col gap-s12">
                <h2
                    v-if="readyToCollect.length > 0"
                    class="text-subheading text-text-primary"
                >
                    {{ t('Everything else') }}
                </h2>

                <ReservationCard
                    v-for="reservation in rest"
                    :key="reservation.id"
                    :reservation="reservation"
                    @cancel="cancel"
                >
                    <template #footer>
                        <p
                            v-if="refusedId === reservation.id && refusal"
                            class="animate-pop-in rounded-r8 bg-status-danger-bg px-s12 py-s8 text-caption-medium text-status-danger-text"
                            role="alert"
                        >
                            {{ refusal }}
                        </p>
                    </template>
                </ReservationCard>
            </section>

            <div
                v-if="reservations.data.length === 0"
                class="flex flex-col items-start gap-s12 rounded-r12 border border-dashed border-border-default bg-bg-surface/50 p-s32"
            >
                <p class="text-body text-text-secondary">
                    {{ emptyMessage }}
                </p>
                <p class="text-caption text-text-muted">
                    {{
                        t(
                            'Reserve a book when every copy is out, and we will hold the next one for you.',
                        )
                    }}
                </p>
                <UiButton size="sm" :href="books.url()">
                    {{ t('Browse catalogue') }}
                </UiButton>
            </div>

            <UiPagination
                :current-page="reservations.meta.current_page"
                :last-page="reservations.meta.last_page"
                :query="{ status: filters.status }"
                :route="(options) => myReservations.url(options)"
            />
        </div>
    </MemberLayout>
</template>
