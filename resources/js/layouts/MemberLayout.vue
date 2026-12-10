<script setup lang="ts">
import type { GlobalEvent } from '@inertiajs/core';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import BookCardSkeleton from '@/components/BookCardSkeleton.vue';
import UiSkeleton from '@/components/ui/UiSkeleton.vue';
import { useTranslations } from '@/composables/useTranslations';
import { cn } from '@/lib/utils';
import { dashboard, logout } from '@/routes';
import { index as books } from '@/routes/books';
import { update as updateLocale } from '@/routes/locale';
import { index as myLoans } from '@/routes/my/loans';
import { index as myReservations } from '@/routes/my/reservations';
import type { User } from '@/types/auth';

/**
 * The frame every signed-in member page sits in.
 *
 * It is the guest frame's sibling and deliberately reads as the same
 * building: the same rail width, the same pill navigation, the same status
 * strip on the library clock. What changes is what an account unlocks —
 * the nav carries the member's own shelves, and the right-hand side carries
 * the member rather than a pair of join buttons.
 *
 * The staff desk keeps its own screens; nothing here is role-aware beyond
 * the one desk link, which is shown only to the roles that can open it.
 */
const props = withDefaults(
    defineProps<{
        /** The nav entry to mark as current. */
        current?: 'overview' | 'loans' | 'reservations' | 'catalogue';
    }>(),
    { current: 'overview' },
);

const { t, locale } = useTranslations();

const page = usePage<{ name: string; auth: { user: User } }>();

const user = computed(() => page.props.auth.user);

/**
 * The library clock, as the guest frame shows it. A member is judged on
 * library time — a due date is a Manila date — so the strip states which
 * clock the page's dates are read on rather than leaving it implied.
 */
const now = ref(new Date());
const clock = window.setInterval(() => (now.value = new Date()), 30_000);

onUnmounted(() => window.clearInterval(clock));

const libraryTime = computed(() =>
    new Intl.DateTimeFormat(locale.value === 'fil' ? 'fil-PH' : 'en-PH', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
        timeZone: 'Asia/Manila',
    }).format(now.value),
);

/**
 * The paper wash the guest pages sit on, so a member crossing from the
 * catalogue into their own shelves does not watch the background change.
 *
 * Unlike the guest frame this does not pin the document to the viewport:
 * a member's list is a long document and should scroll as one.
 */
onMounted(() => document.body.classList.add('app-paper'));
onUnmounted(() => document.body.classList.remove('app-paper'));

/** The member's initial, for the avatar the design puts beside the name. */
const initial = computed(() => user.value.name.charAt(0).toUpperCase());

/**
 * The skeleton a member page shows while the next one is in flight.
 *
 * This is the guest frame's behaviour, kept identical on purpose: only the
 * content region swaps, so the header, status strip and footer stay put and
 * a click never looks like it reset the whole page.
 *
 * The skeleton is held back for a beat so an instant, cached navigation
 * never flashes one; past that beat, showing *something* is what the
 * Doherty threshold calls for.
 */
const isNavigating = ref(false);
const showSkeleton = ref(false);
let skeletonDelay: number | undefined;

/**
 * Which placeholder to draw. The catalogue is a grid of cards, the
 * overview is tiles over two short card lists, and a shelf is tiles over
 * one longer list — so the placeholder matches the shape of what is about
 * to arrive rather than standing in for all three.
 */
const skeletonKind = ref<'grid' | 'overview' | 'list'>('overview');

/** The nav tab a destination path lights up. A book's own page keeps the
 *  catalogue tab current, the same way the guest frame treats it. */
function navEntryForPath(pathname: string): typeof props.current | undefined {
    if (pathname === dashboard.url()) {
        return 'overview';
    }

    if (pathname === myLoans.url()) {
        return 'loans';
    }

    if (pathname === myReservations.url()) {
        return 'reservations';
    }

    if (pathname === books.url() || pathname.startsWith(`${books.url()}/`)) {
        return 'catalogue';
    }

    return undefined;
}

/** The placeholder a destination path should be given. */
function skeletonKindForPath(pathname: string): typeof skeletonKind.value {
    if (pathname === books.url()) {
        return 'grid';
    }

    return pathname === dashboard.url() ? 'overview' : 'list';
}

/**
 * The tab a member sees highlighted. It follows the page the server last
 * confirmed until a navigation starts, then jumps to the destination's tab
 * right away — same beat as the skeleton — so the nav never looks like it
 * is still pointing at the page the member just left.
 */
const pendingNavEntry = ref<typeof props.current | null>(null);
const activeNavEntry = computed(() => pendingNavEntry.value ?? props.current);

const stopStart = router.on('start', (event: GlobalEvent<'start'>) => {
    const { url, preserveState } = event.detail.visit;

    pendingNavEntry.value = navEntryForPath(url.pathname) ?? null;

    // A visit that preserves state is a page refining its own props — a
    // filter, a sort, a page turn — not a move to a different page. The
    // page itself owns the loading state for that; the layout's full-page
    // skeleton is only for an actual change of page.
    if (preserveState) {
        return;
    }

    isNavigating.value = true;
    skeletonKind.value = skeletonKindForPath(url.pathname);

    window.clearTimeout(skeletonDelay);
    skeletonDelay = window.setTimeout(() => {
        if (isNavigating.value) {
            showSkeleton.value = true;
        }
    }, 120);
});

const stopFinish = router.on('finish', () => {
    isNavigating.value = false;
    showSkeleton.value = false;
    pendingNavEntry.value = null;
    window.clearTimeout(skeletonDelay);
});

onUnmounted(() => {
    stopStart();
    stopFinish();
    window.clearTimeout(skeletonDelay);
});

/** Whether the small-screen navigation is open. */
const navOpen = ref(false);

/** Whether the account menu is open. */
const accountOpen = ref(false);

const accountRef = ref<HTMLElement | null>(null);

function closeAccountOutside(event: MouseEvent) {
    if (!accountRef.value?.contains(event.target as Node)) {
        accountOpen.value = false;
    }
}

function closeAccountOnEscape(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        accountOpen.value = false;
    }
}

watch(accountOpen, (open) => {
    if (open) {
        document.addEventListener('click', closeAccountOutside);
        document.addEventListener('keydown', closeAccountOnEscape);
    } else {
        document.removeEventListener('click', closeAccountOutside);
        document.removeEventListener('keydown', closeAccountOnEscape);
    }
});

onUnmounted(() => {
    document.removeEventListener('click', closeAccountOutside);
    document.removeEventListener('keydown', closeAccountOnEscape);
});

/**
 * Switch language. A member has an account, but the choice is still kept in
 * the session, the same way the guest pages keep it, so there is one path
 * through the application for it rather than two.
 */
const switchingTo = ref<'en' | 'fil' | null>(null);

const localeOptions = ['en', 'fil'] as const;
const localeLabels: Record<'en' | 'fil', string> = { en: 'EN', fil: 'FIL' };

const currentLocaleLabel = computed(
    () =>
        localeLabels[
            switchingTo.value ?? (locale.value === 'fil' ? 'fil' : 'en')
        ],
);

function switchTo(next: 'en' | 'fil') {
    localeMenuOpen.value = false;

    if (next === locale.value) {
        return;
    }

    switchingTo.value = next;
    router.post(
        updateLocale.url(),
        { locale: next },
        { preserveScroll: true, onFinish: () => (switchingTo.value = null) },
    );
}

/** Whether the language menu is open, desktop and mobile share one flag. */
const localeMenuOpen = ref(false);

const localeMenuRef = ref<HTMLElement | null>(null);

function closeLocaleMenuOutside(event: MouseEvent) {
    if (!localeMenuRef.value?.contains(event.target as Node)) {
        localeMenuOpen.value = false;
    }
}

function closeLocaleMenuOnEscape(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        localeMenuOpen.value = false;
    }
}

watch(localeMenuOpen, (open) => {
    if (open) {
        document.addEventListener('click', closeLocaleMenuOutside);
        document.addEventListener('keydown', closeLocaleMenuOnEscape);
    } else {
        document.removeEventListener('click', closeLocaleMenuOutside);
        document.removeEventListener('keydown', closeLocaleMenuOnEscape);
    }
});

onUnmounted(() => {
    document.removeEventListener('click', closeLocaleMenuOutside);
    document.removeEventListener('keydown', closeLocaleMenuOnEscape);
});

const localeOptionClasses = (active: boolean) =>
    cn(
        'transition-colors duration-120',
        active
            ? 'bg-bg-subtle text-text-primary'
            : 'text-text-secondary hover:bg-bg-subtle hover:text-text-primary',
    );

const navLinkClasses = (active: boolean) =>
    cn(
        'rounded-full px-s12 py-s4 text-caption-medium transition-colors duration-120',
        active
            ? 'bg-action-primary-bg text-action-primary-text'
            : 'text-text-secondary hover:text-text-primary',
    );

const mobileLinkClasses =
    'rounded-r8 px-s12 py-s8 text-body text-text-secondary transition-colors duration-120 hover:bg-bg-subtle hover:text-text-primary';

const navEntries = computed(() => [
    { key: 'overview' as const, href: dashboard.url(), label: t('Overview') },
    { key: 'loans' as const, href: myLoans.url(), label: t('My loans') },
    {
        key: 'reservations' as const,
        href: myReservations.url(),
        label: t('My reservations'),
    },
    { key: 'catalogue' as const, href: books.url(), label: t('Catalogue') },
]);
</script>

<template>
    <div class="flex min-h-dvh flex-col text-text-primary">
        <header
            class="sticky top-0 z-20 shrink-0 border-b border-border-default bg-bg-surface/80 backdrop-blur-sm"
        >
            <div
                class="mx-auto flex w-full max-w-[1600px] items-center gap-s24 px-s16 py-s12 md:px-s24"
            >
                <Link
                    :href="dashboard.url()"
                    class="flex shrink-0 items-center gap-s8"
                >
                    <span
                        class="flex size-8 shrink-0 items-center justify-center rounded-r8 bg-action-primary-bg text-body-strong text-action-primary-text"
                        aria-hidden="true"
                    >
                        {{ page.props.name.charAt(0) }}
                    </span>
                    <span class="flex flex-col leading-none">
                        <span class="text-body-strong text-text-primary">
                            {{ page.props.name }}
                        </span>
                        <span
                            class="hidden text-caption text-text-muted sm:block"
                        >
                            {{ t('Your library') }}
                        </span>
                    </span>
                </Link>

                <nav
                    class="hidden items-center gap-s4 rounded-full bg-bg-subtle p-s4 lg:flex"
                    :aria-label="t('Main')"
                >
                    <Link
                        v-for="entry in navEntries"
                        :key="entry.key"
                        :href="entry.href"
                        :class="navLinkClasses(activeNavEntry === entry.key)"
                    >
                        {{ entry.label }}
                    </Link>
                </nav>

                <div class="ml-auto flex items-center gap-s8 md:gap-s12">
                    <!-- The language pill, as the guest header carries it, so
                         switching language is in the same place before and
                         after signing in. -->
                    <div ref="localeMenuRef" class="relative hidden sm:block">
                        <button
                            type="button"
                            class="flex min-h-10 items-center gap-s4 rounded-full border border-border-default px-s12 py-s4 text-caption-medium text-text-secondary transition-colors duration-120 hover:text-text-primary active:scale-95"
                            :aria-expanded="localeMenuOpen"
                            :aria-label="t('Language')"
                            @click="localeMenuOpen = !localeMenuOpen"
                        >
                            {{ currentLocaleLabel }}
                            <svg
                                class="size-3 transition-transform duration-120"
                                :class="{ 'rotate-180': localeMenuOpen }"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M6 9l6 6 6-6" />
                            </svg>
                        </button>

                        <ul
                            v-if="localeMenuOpen"
                            class="absolute right-0 z-30 mt-s4 w-24 origin-top-right animate-pop-in rounded-r8 border border-border-default bg-bg-surface p-s4 shadow-lg"
                            role="listbox"
                            :aria-label="t('Language')"
                        >
                            <li v-for="option in localeOptions" :key="option">
                                <button
                                    type="button"
                                    class="min-h-9 w-full rounded-r4 px-s8 py-s4 text-left text-caption-medium active:scale-95"
                                    :class="
                                        localeOptionClasses(locale === option)
                                    "
                                    role="option"
                                    :aria-selected="locale === option"
                                    @click="switchTo(option)"
                                >
                                    {{ localeLabels[option] }}
                                </button>
                            </li>
                        </ul>
                    </div>

                    <!-- The account menu: who is signed in, and the way out. -->
                    <div ref="accountRef" class="relative">
                        <button
                            type="button"
                            class="flex min-h-10 items-center gap-s8 rounded-full border border-border-default py-s4 pr-s12 pl-s4 transition-colors duration-120 hover:border-border-strong active:scale-95"
                            :aria-expanded="accountOpen"
                            :aria-label="t('Account')"
                            @click="accountOpen = !accountOpen"
                        >
                            <span
                                class="flex size-8 shrink-0 items-center justify-center rounded-full bg-bg-subtle text-caption-medium text-text-primary"
                                aria-hidden="true"
                            >
                                {{ initial }}
                            </span>
                            <span
                                class="hidden max-w-32 truncate text-caption-medium text-text-secondary sm:block"
                            >
                                {{ user.name }}
                            </span>
                        </button>

                        <div
                            v-if="accountOpen"
                            class="absolute right-0 z-30 mt-s4 w-56 origin-top-right animate-pop-in rounded-r8 border border-border-default bg-bg-surface p-s8 shadow-lg"
                        >
                            <p
                                class="truncate px-s8 py-s4 text-caption text-text-muted"
                            >
                                {{ user.email }}
                            </p>

                            <div class="my-s4 border-t border-border-default" />

                            <Link
                                :href="logout.url()"
                                method="post"
                                as="button"
                                class="w-full rounded-r4 px-s8 py-s8 text-left text-body-medium text-text-secondary transition-colors duration-120 hover:bg-bg-subtle hover:text-text-primary"
                                @click="accountOpen = false"
                            >
                                {{ t('Log out') }}
                            </Link>
                        </div>
                    </div>

                    <button
                        type="button"
                        class="flex size-10 items-center justify-center rounded-full border border-border-default text-text-secondary transition-colors duration-120 hover:text-text-primary active:scale-95 lg:hidden"
                        :aria-expanded="navOpen"
                        :aria-label="t('Menu')"
                        @click="navOpen = !navOpen"
                    >
                        <svg
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            aria-hidden="true"
                        >
                            <path v-if="!navOpen" d="M4 7h16M4 12h16M4 17h16" />
                            <path v-else d="M6 6l12 12M18 6L6 18" />
                        </svg>
                    </button>
                </div>
            </div>

            <nav
                v-if="navOpen"
                class="max-h-[60dvh] origin-top animate-pop-in overflow-y-auto border-t border-border-default px-s16 py-s12 lg:hidden"
                :aria-label="t('Menu')"
            >
                <div class="mx-auto flex w-full max-w-[1600px] flex-col gap-s4">
                    <Link
                        v-for="entry in navEntries"
                        :key="entry.key"
                        :href="entry.href"
                        :class="mobileLinkClasses"
                        @click="navOpen = false"
                    >
                        {{ entry.label }}
                    </Link>

                    <div
                        class="mt-s8 flex items-center gap-s12 border-t border-border-default pt-s12 sm:hidden"
                    >
                        <div
                            class="flex items-center gap-s4 rounded-full border border-border-default p-s4"
                            role="group"
                            :aria-label="t('Language')"
                        >
                            <button
                                v-for="option in localeOptions"
                                :key="option"
                                type="button"
                                class="rounded-full px-s8 py-s4 text-caption-medium"
                                :class="localeOptionClasses(locale === option)"
                                :aria-pressed="locale === option"
                                @click="switchTo(option)"
                            >
                                {{ localeLabels[option] }}
                            </button>
                        </div>
                    </div>
                </div>
            </nav>
        </header>

        <!-- The status strip. It names the clock every date on the page is
             written on, which is the library's and not the reader's. -->
        <div class="shrink-0 border-b border-border-default bg-bg-surface/60">
            <div
                class="mx-auto flex w-full max-w-[1600px] flex-wrap items-center gap-x-s12 gap-y-s4 px-s16 py-s8 md:px-s24"
            >
                <span class="text-caption text-text-muted">
                    {{ t('Signed in') }}
                </span>

                <div class="ml-auto flex items-center gap-s8">
                    <span
                        class="size-1.5 shrink-0 animate-pulse rounded-full bg-status-ok-text"
                        aria-hidden="true"
                    />
                    <span class="text-caption text-text-muted">
                        {{ t(':time (Manila)', { time: libraryTime }) }}
                    </span>
                </div>
            </div>
        </div>

        <main class="flex min-h-0 flex-1 flex-col">
            <div
                class="mx-auto w-full max-w-[1600px] flex-1 px-s16 py-s24 md:px-s24 md:py-s32"
            >
                <!-- The catalogue, reached from the member nav, is the same
                     grid of cards a guest sees, so it gets the same
                     placeholder. -->
                <div
                    v-if="showSkeleton && skeletonKind === 'grid'"
                    class="flex flex-col gap-s24"
                    aria-hidden="true"
                >
                    <div class="flex flex-col gap-s16">
                        <UiSkeleton class="h-7 w-72 max-w-full" />
                        <UiSkeleton class="h-4 w-96 max-w-full" />
                    </div>
                    <div class="flex flex-wrap items-center gap-s8">
                        <UiSkeleton class="h-10 w-full sm:max-w-xs" />
                        <UiSkeleton
                            v-for="n in 5"
                            :key="n"
                            class="h-9 w-20"
                            rounded="full"
                        />
                    </div>
                    <div
                        class="grid grid-cols-1 gap-s12 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5"
                    >
                        <BookCardSkeleton v-for="n in 10" :key="n" />
                    </div>
                </div>

                <!-- The overview: a greeting, four tiles, then two short
                     runs of cards under their own headings. -->
                <div
                    v-else-if="showSkeleton && skeletonKind === 'overview'"
                    class="flex flex-col gap-s32"
                    aria-hidden="true"
                >
                    <div class="flex flex-col gap-s4">
                        <UiSkeleton class="h-8 w-64 max-w-full" />
                        <UiSkeleton class="h-4 w-80 max-w-full" />
                    </div>

                    <div class="grid grid-cols-2 gap-s12 lg:grid-cols-4">
                        <UiSkeleton v-for="n in 4" :key="n" class="h-20" />
                    </div>

                    <div
                        v-for="section in 2"
                        :key="section"
                        class="flex flex-col gap-s16"
                    >
                        <div class="flex items-center gap-s12">
                            <UiSkeleton class="h-6 w-40" />
                            <UiSkeleton class="ml-auto h-8 w-32" />
                        </div>
                        <UiSkeleton v-for="n in 2" :key="n" class="h-28" />
                    </div>
                </div>

                <!-- A shelf — loans or reservations: a heading, the summary
                     strip, the filter chips, then the list itself. -->
                <div
                    v-else-if="showSkeleton"
                    class="flex flex-col gap-s24"
                    aria-hidden="true"
                >
                    <div class="flex flex-col gap-s4">
                        <UiSkeleton class="h-8 w-56 max-w-full" />
                        <UiSkeleton class="h-4 w-80 max-w-full" />
                    </div>

                    <div class="grid grid-cols-2 gap-s12 sm:grid-cols-4">
                        <UiSkeleton v-for="n in 4" :key="n" class="h-20" />
                    </div>

                    <div class="flex flex-wrap items-center gap-s8">
                        <UiSkeleton
                            v-for="n in 4"
                            :key="n"
                            class="h-9 w-24"
                            rounded="full"
                        />
                    </div>

                    <div class="flex flex-col gap-s12">
                        <UiSkeleton v-for="n in 4" :key="n" class="h-28" />
                    </div>
                </div>

                <slot v-else />
            </div>

            <footer
                class="mt-auto shrink-0 border-t border-border-default bg-bg-surface/60"
            >
                <div
                    class="mx-auto w-full max-w-[1600px] px-s16 py-s16 text-caption text-text-muted md:px-s24"
                >
                    {{
                        t('© :year :library', {
                            year: new Date().getFullYear(),
                            library: page.props.name,
                        })
                    }}
                </div>
            </footer>
        </main>
    </div>
</template>
