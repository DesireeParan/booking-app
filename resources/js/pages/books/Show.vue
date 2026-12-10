<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AvailabilityBar from '@/components/AvailabilityBar.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiCard from '@/components/ui/UiCard.vue';
import { useTranslations } from '@/composables/useTranslations';
import MemberLayout from '@/layouts/MemberLayout.vue';
import { index as books, reserve } from '@/routes/books';
import type { CopyStatus, MemberBookDetail } from '@/types/member';

/**
 * A book's page, as a signed-in member sees it.
 *
 * This is where an account changes what the catalogue can do: a member can
 * join the queue for a title whose copies are all out. The public page's
 * equivalent panel offers a log-in link instead.
 *
 * Only one of the reasons a reservation can be refused is knowable from
 * what this page already holds — that a copy is on the shelf, so the member
 * should borrow it rather than queue for it — and that one is said up front.
 * The other five depend on the member's own account (an overdue loan, an
 * unpaid fine, a reservation they already hold, how many they have) and
 * ReserveBook has no `refusalFor()` to ask ahead of time, unlike RenewLoan.
 * So the button stays live and the refusal is shown after the click, in the
 * server's own words. A guessed reason would be worse than a late one.
 */
const props = defineProps<{ book: { data: MemberBookDetail } }>();

const { t } = useTranslations();

const page = usePage<{ flash: { success: string | null } }>();

const book = computed(() => props.book.data);

const byline = computed(() =>
    book.value.authors.length > 0
        ? book.value.authors.join(', ')
        : t('Author unknown'),
);

const isAvailable = computed(() => book.value.available_copies_count > 0);

const reserveForm = useForm({});

/** A refusal from ReserveBook arrives as a validation error on `book`. */
const refusal = computed(
    () => (reserveForm.errors as Record<string, string | undefined>).book,
);

const success = computed(() => page.props.flash.success);

function reserveBook() {
    reserveForm.post(reserve.url(book.value.id), { preserveScroll: true });
}

/**
 * The copies table. A member sees the physical copies and their barcodes —
 * the public resource carries none, which is what keeps them off the guest
 * page — but there is nothing here to act on: taking a copy off the shelf
 * is a desk action, on a desk screen.
 */
const copyTone: Record<CopyStatus, 'ok' | 'info' | 'warn' | 'danger' | 'off'> =
    {
        available: 'ok',
        on_loan: 'info',
        on_hold: 'warn',
        lost: 'danger',
        damaged: 'danger',
    };

const copyLabels = computed<Record<CopyStatus, string>>(() => ({
    available: t('On the shelf'),
    on_loan: t('On loan'),
    on_hold: t('On hold'),
    lost: t('Lost'),
    damaged: t('Damaged'),
}));
</script>

<template>
    <MemberLayout current="catalogue">
        <Head :title="book.title" />

        <div class="flex flex-col gap-s24">
            <UiButton variant="ghost" size="sm" :href="books.url()">
                {{ t('Back to the catalogue') }}
            </UiButton>

            <div class="grid gap-s24 md:grid-cols-[240px_1fr] md:gap-s32">
                <div class="mx-auto w-full max-w-[200px] md:mx-0 md:max-w-none">
                    <img
                        v-if="book.cover_path"
                        :src="`/storage/${book.cover_path}`"
                        :alt="t('Cover of :title', { title: book.title })"
                        class="w-full rounded-r12 border border-border-default object-cover"
                    />
                    <div
                        v-else
                        class="flex aspect-[2/3] w-full items-center justify-center rounded-r12 border border-border-default bg-bg-subtle text-caption text-text-muted"
                    >
                        {{ t('No cover') }}
                    </div>
                </div>

                <div class="flex flex-col gap-s16">
                    <div class="flex flex-col gap-s4">
                        <h1
                            class="text-heading text-text-primary sm:text-title"
                        >
                            {{ book.title }}
                        </h1>
                        <p class="text-body text-text-secondary">
                            {{ byline }}
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-s8">
                        <UiBadge v-if="book.category" tone="info">
                            {{ book.category }}
                        </UiBadge>
                        <UiBadge v-if="book.published_year" tone="off">
                            {{ book.published_year }}
                        </UiBadge>
                        <UiBadge v-if="book.isbn" tone="off">
                            {{ t('ISBN') }} {{ book.isbn }}
                        </UiBadge>
                    </div>

                    <p
                        v-if="book.description"
                        class="max-w-prose text-body text-text-secondary"
                    >
                        {{ book.description }}
                    </p>

                    <!-- The action panel: what a member can do about this
                         book right now, and what the library says back. -->
                    <UiCard class="flex max-w-xl flex-col gap-s12">
                        <h2 class="text-subheading text-text-primary">
                            {{ t('Availability') }}
                        </h2>

                        <AvailabilityBar
                            :available="book.available_copies_count"
                            :total="book.copies_count"
                        />

                        <p class="text-body text-text-secondary">
                            <template v-if="isAvailable">
                                {{
                                    t(':available of :total available', {
                                        available: book.available_copies_count,
                                        total: book.copies_count,
                                    })
                                }}
                            </template>
                            <template v-else>
                                {{ t('All copies on loan') }}
                            </template>
                        </p>

                        <p
                            v-if="success"
                            class="animate-pop-in rounded-r8 bg-status-ok-bg px-s12 py-s8 text-caption-medium text-status-ok-text"
                            role="status"
                        >
                            {{ success }}
                        </p>

                        <p
                            v-if="refusal"
                            class="animate-pop-in rounded-r8 bg-status-danger-bg px-s12 py-s8 text-caption-medium text-status-danger-text"
                            role="alert"
                        >
                            {{ refusal }}
                        </p>

                        <!-- A copy is on the shelf: the library would refuse
                             a reservation for exactly this reason, so the
                             page says so rather than offering a button that
                             is certain to be turned down. -->
                        <template v-if="isAvailable">
                            <p class="text-caption text-text-muted">
                                {{
                                    t(
                                        'A copy is on the shelf. Borrow it at the desk — there is no need to reserve.',
                                    )
                                }}
                            </p>
                        </template>

                        <template v-else>
                            <p class="text-caption text-text-muted">
                                {{
                                    t(
                                        'Every copy is out. Join the queue and we will email you when one comes back.',
                                    )
                                }}
                            </p>

                            <UiButton
                                :disabled="reserveForm.processing"
                                @click="reserveBook"
                            >
                                {{ t('Reserve') }}
                            </UiButton>
                        </template>
                    </UiCard>
                </div>
            </div>

            <!-- The copies this library owns. A member may see them; this is
                 the one thing the public page does not carry at all. -->
            <section
                v-if="book.copies.length > 0"
                class="flex flex-col gap-s12"
            >
                <h2 class="text-subheading text-text-primary">
                    {{ t('Copies') }}
                </h2>

                <UiCard :padded="false" class="overflow-hidden">
                    <table class="w-full border-collapse text-left">
                        <thead>
                            <tr class="border-b border-border-default">
                                <th
                                    class="px-s16 py-s12 text-caption font-normal text-text-muted"
                                >
                                    {{ t('Barcode') }}
                                </th>
                                <th
                                    class="px-s16 py-s12 text-caption font-normal text-text-muted"
                                >
                                    {{ t('Status') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="copy in book.copies"
                                :key="copy.id"
                                class="border-b border-border-default last:border-b-0"
                            >
                                <td
                                    class="px-s16 py-s12 font-mono text-caption-medium text-text-secondary"
                                >
                                    {{ copy.barcode }}
                                </td>
                                <td class="px-s16 py-s12">
                                    <UiBadge :tone="copyTone[copy.status]">
                                        {{ copyLabels[copy.status] }}
                                    </UiBadge>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </UiCard>
            </section>
        </div>
    </MemberLayout>
</template>
