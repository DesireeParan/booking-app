<script setup lang="ts">
import type { GlobalEvent } from '@inertiajs/core';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import BookCardSkeleton from '@/components/BookCardSkeleton.vue';
import UiButton from '@/components/ui/UiButton.vue';
import UiSkeleton from '@/components/ui/UiSkeleton.vue';
import { useTranslations } from '@/composables/useTranslations';
import { cn } from '@/lib/utils';
import { home, howToJoin, login, register, visitUs } from '@/routes';
import { index as books } from '@/routes/books';
import { update as updateLocale } from '@/routes/locale';

/**
 * The frame every public page sits in.
 *
 * The page runs to the edge of the window and its content is held on a
 * centred rail, so a wide monitor gets more catalogue rather than a wider
 * margin. A guest has no account, so the avatar, the notification bell and
 * the staff actions in the design are not here.
 */
const props = withDefaults(
    defineProps<{
        /** The nav entry to mark as current. */
        current?: 'catalogue' | 'home' | 'how-to-join' | 'visit-us';
        /** Copies owned and copies free, when the page knows them. */
        copies?: number | null;
        available?: number | null;
    }>(),
    { current: 'home', copies: null, available: null },
);

const { t, locale } = useTranslations();

const page = usePage<{ name: string }>();

/**
 * The library clock. The design puts Manila time in the strip, and the
 * library runs on Manila time whatever the visitor device is set to.
 */
const now = ref(new Date());
const clock = window.setInterval(() => (now.value = new Date()), 30_000);

onUnmounted(() => window.clearInterval(clock));

/**
 * Hold the document to the viewport while a guest page is on screen, so the
 * content region is the only thing that scrolls.
 *
 * The class is removed again on the way out, because the signed-in pages and
 * the authentication screens are ordinary documents that have to scroll.
 */
onMounted(() => {
    document.documentElement.classList.add('app-shell');
    document.body.classList.add('app-paper');
});

onUnmounted(() => {
    document.documentElement.classList.remove('app-shell');
    document.body.classList.remove('app-paper');
});

/**
 * The skeleton a guest page shows while the next one is in flight.
 *
 * Only the content region swaps: the header, status strip and footer are
 * already on screen and stay there, so a click never looks like it reset
 * the whole page — just the part that is actually waiting on the server.
 *
 * The skeleton is held back for a beat so an instant, cached navigation
 * never flashes one; past that beat, showing *something* is what the
 * Doherty threshold calls for.
 */
const isNavigating = ref(false);
const showSkeleton = ref(false);
let skeletonDelay: number | undefined;

/** The catalogue is a grid of cards; every other guest page is prose and
 *  panels. Picking the skeleton from the destination URL means the
 *  placeholder matches the shape of what is about to arrive. */
const skeletonKind = ref<'grid' | 'page'>('page');

/** The nav tab a destination path lights up. A book's own page (`/books/1`)
 *  keeps the catalogue tab current, matching what `Show.vue` already passes
 *  as its own `current` prop. */
function navEntryForPath(pathname: string): typeof props.current | undefined {
    if (pathname === home.url()) {
        return 'home';
    }

    if (pathname === howToJoin.url()) {
        return 'how-to-join';
    }

    if (pathname === visitUs.url()) {
        return 'visit-us';
    }

    if (pathname === books.url() || pathname.startsWith(`${books.url()}/`)) {
        return 'catalogue';
    }

    return undefined;
}

/**
 * The tab a guest sees highlighted. It follows the page the server last
 * confirmed until a navigation starts, then jumps to the destination's tab
 * right away — same beat as the skeleton — so the nav never looks like it
 * is still pointing at the page the visitor just left.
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
    skeletonKind.value = url.pathname === books.url() ? 'grid' : 'page';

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

/** How many copies are out on loan, from the two totals the page passes. */
const onLoan = computed(() =>
    props.copies !== null && props.available !== null
        ? props.copies - props.available
        : null,
);

/** Whether the small-screen navigation is open. */
const navOpen = ref(false);

/** Whether the language menu is open, desktop and mobile share one flag. */
const localeMenuOpen = ref(false);

const localeLabels: Record<'en' | 'fil', string> = { en: 'EN', fil: 'FIL' };
const localeOptions = ['en', 'fil'] as const;

const currentLocaleLabel = computed(() => {
    const active: 'en' | 'fil' =
        switchingTo.value ?? (locale.value === 'fil' ? 'fil' : 'en');

    return localeLabels[active];
});

/**
 * Remember the chosen language and reload the page in it. The choice is
 * kept in the session, because a guest has no account to save it on.
 */
/** Set the instant the switch is requested, so the button can show its
 *  pressed state before the round trip resolves (the Doherty threshold:
 *  under ~400ms needs no spinner, but the press itself must be immediate). */
const switchingTo = ref<'en' | 'fil' | null>(null);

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
</script>

<template>
    <div class="flex h-dvh flex-col overflow-hidden text-text-primary">
        <header
            class="shrink-0 border-b border-border-default bg-bg-surface/80 backdrop-blur-sm"
        >
            <div
                class="mx-auto flex w-full max-w-[1600px] items-center gap-s24 px-s16 py-s12 md:px-s24"
            >
                <Link
                    :href="home.url()"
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
                            {{ t('Pasig City Library') }}
                        </span>
                    </span>
                </Link>

                <!-- Wide screens carry the navigation inline, as one pill
                     cluster on a subtle track, matching the design's nav bar. -->
                <nav
                    class="hidden items-center gap-s4 rounded-full bg-bg-subtle p-s4 lg:flex"
                    :aria-label="t('Main')"
                >
                    <Link
                        :href="home.url()"
                        :class="navLinkClasses(activeNavEntry === 'home')"
                    >
                        {{ t('Overview') }}
                    </Link>
                    <Link
                        :href="books.url()"
                        :class="navLinkClasses(activeNavEntry === 'catalogue')"
                    >
                        {{ t('Catalogue') }}
                    </Link>
                    <Link
                        :href="howToJoin.url()"
                        :class="
                            navLinkClasses(activeNavEntry === 'how-to-join')
                        "
                    >
                        {{ t('How to join') }}
                    </Link>
                    <Link
                        :href="visitUs.url()"
                        :class="navLinkClasses(activeNavEntry === 'visit-us')"
                    >
                        {{ t('Visit us') }}
                    </Link>
                </nav>

                <div class="ml-auto flex items-center gap-s8 md:gap-s12">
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
                            class="absolute right-0 z-10 mt-s4 w-24 origin-top-right animate-pop-in rounded-r8 border border-border-default bg-bg-surface p-s4 shadow-lg"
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

                    <UiButton
                        variant="ghost"
                        size="sm"
                        :href="login.url()"
                        class="hidden sm:inline-flex"
                    >
                        {{ t('Log in') }}
                    </UiButton>
                    <UiButton size="sm" :href="register.url()">
                        {{ t('Join') }}
                    </UiButton>

                    <!-- Small screens get a disclosure instead of the inline nav. -->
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

            <!-- The small-screen navigation panel. -->
            <nav
                v-if="navOpen"
                class="max-h-[60dvh] origin-top animate-pop-in overflow-y-auto border-t border-border-default px-s16 py-s12 lg:hidden"
                :aria-label="t('Menu')"
            >
                <div class="mx-auto flex w-full max-w-[1600px] flex-col gap-s4">
                    <Link
                        :href="home.url()"
                        class="rounded-r8 px-s12 py-s8 text-body text-text-secondary transition-colors duration-120 hover:bg-bg-subtle hover:text-text-primary"
                        @click="navOpen = false"
                    >
                        {{ t('Overview') }}
                    </Link>
                    <Link
                        :href="books.url()"
                        class="rounded-r8 px-s12 py-s8 text-body text-text-secondary transition-colors duration-120 hover:bg-bg-subtle hover:text-text-primary"
                        @click="navOpen = false"
                    >
                        {{ t('Catalogue') }}
                    </Link>
                    <Link
                        :href="howToJoin.url()"
                        class="rounded-r8 px-s12 py-s8 text-body text-text-secondary transition-colors duration-120 hover:bg-bg-subtle hover:text-text-primary"
                        @click="navOpen = false"
                    >
                        {{ t('How to join') }}
                    </Link>
                    <Link
                        :href="visitUs.url()"
                        class="rounded-r8 px-s12 py-s8 text-body text-text-secondary transition-colors duration-120 hover:bg-bg-subtle hover:text-text-primary"
                        @click="navOpen = false"
                    >
                        {{ t('Visit us') }}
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

                        <UiButton variant="ghost" size="sm" :href="login.url()">
                            {{ t('Log in') }}
                        </UiButton>
                    </div>
                </div>
            </nav>
        </header>

        <!-- The status strip. In the design this also carries the staff
             sub-navigation; a guest has one collection to look at, so what
             is left is the library clock and the size of the shelf. -->
        <div class="shrink-0 border-b border-border-default bg-bg-surface/60">
            <div
                class="mx-auto flex w-full max-w-[1600px] flex-wrap items-center gap-x-s12 gap-y-s4 px-s16 py-s8 md:px-s24"
            >
                <span class="text-caption text-text-muted">
                    {{ t('Public catalogue') }}
                </span>

                <div class="ml-auto flex items-center gap-s8">
                    <span
                        class="size-1.5 shrink-0 animate-pulse rounded-full bg-status-ok-text"
                        aria-hidden="true"
                    />
                    <span class="text-caption text-text-muted">
                        {{ t(':time (Manila)', { time: libraryTime }) }}
                        <template v-if="copies !== null">
                            · {{ t(':count copies', { count: copies }) }}
                            <template v-if="onLoan !== null">
                                · {{ t(':count out', { count: onLoan }) }}
                            </template>
                        </template>
                    </span>
                </div>
            </div>
        </div>

        <!--
            The scrolling region is itself a column, so that a page shorter
            than the viewport still puts its footer at the bottom: the content
            wrapper takes the slack with flex-1, rather than the footer
            floating up to wherever the content happens to end.
        -->
        <main class="flex min-h-0 flex-1 flex-col overflow-y-auto">
            <div
                class="mx-auto w-full max-w-[1600px] flex-1 px-s16 py-s24 md:px-s24 md:py-s32"
            >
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

                <div
                    v-else-if="showSkeleton"
                    class="flex flex-col gap-s24"
                    aria-hidden="true"
                >
                    <div class="flex flex-col gap-s4">
                        <UiSkeleton class="h-7 w-64 max-w-full" />
                        <UiSkeleton class="h-4 w-80 max-w-full" />
                    </div>
                    <div
                        class="flex max-w-xl flex-col gap-s12 rounded-r12 border border-border-default p-s16"
                    >
                        <UiSkeleton class="h-4 w-full" />
                        <UiSkeleton class="h-4 w-11/12" />
                        <UiSkeleton class="h-4 w-4/5" />
                        <UiSkeleton class="mt-s8 h-10 w-36" />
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
