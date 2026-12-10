import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * The shape of the props every page is given by HandleInertiaRequests.
 */
type SharedProps = {
    locale: string;
    translations: Record<string, string>;
};

/**
 * Read user-facing text out of the language files instead of the component.
 *
 * `t` takes the English string as its key, which is how Laravel's own JSON
 * translation files work, so the key reads as the sentence it stands for and
 * a missing Filipino line falls back to English rather than to a blank.
 *
 * Placeholders are written Laravel's way, `:name`, and replaced here so the
 * two sides of the application agree on one syntax.
 */
export function useTranslations() {
    const page = usePage<SharedProps>();

    const locale = computed(() => page.props.locale);

    function t(
        key: string,
        replacements: Record<string, string | number> = {},
    ) {
        const line = page.props.translations?.[key] ?? key;

        return Object.entries(replacements).reduce(
            (text, [name, value]) => text.replaceAll(`:${name}`, String(value)),
            line,
        );
    }

    /**
     * Render a date in the library's own time zone, so a reader abroad is
     * told the library's closing day rather than their own.
     */
    function formatDate(value: string | null | undefined) {
        if (!value) {
            return '';
        }

        return new Intl.DateTimeFormat(
            locale.value === 'fil' ? 'fil-PH' : 'en-PH',
            {
                dateStyle: 'medium',
                timeZone: 'Asia/Manila',
            },
        ).format(new Date(value));
    }

    /**
     * Render a date and the time of day on it, for the moments where the
     * hour is the point — when a held copy goes back on the shelf, say.
     */
    function formatDateTime(value: string | null | undefined) {
        if (!value) {
            return '';
        }

        return new Intl.DateTimeFormat(
            locale.value === 'fil' ? 'fil-PH' : 'en-PH',
            {
                dateStyle: 'medium',
                timeStyle: 'short',
                hour12: false,
                timeZone: 'Asia/Manila',
            },
        ).format(new Date(value));
    }

    return { t, locale, formatDate, formatDateTime };
}

/**
 * The calendar date a moment falls on, read on the library's clock.
 *
 * `en-CA` is used because it formats as YYYY-MM-DD, which sorts and compares
 * as a string. The point is to get the *date in Manila* out of a UTC instant
 * without pulling in a date library.
 */
function libraryDate(value: Date): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(value);
}

/**
 * How many whole calendar days lie between today and `value`, counted on the
 * library's clock: positive in the future, 0 for today, negative in the past.
 *
 * This is deliberately the same rule the server counts by
 * (`docs/decisions/008-calendar-days-on-the-library-clock.md`): both moments
 * are converted to Manila, their dates are read there, and those dates are
 * compared. Counting elapsed hours instead would let the page tell a member a
 * book is due "in 0 days" while the server still considers it due today, and
 * the member is judged by the server.
 */
export function calendarDaysUntil(
    value: string,
    from: Date = new Date(),
): number {
    // Parsed back as UTC midnight on each side, so the subtraction is between
    // two dates and never between two moments in different offsets.
    const target = Date.parse(`${libraryDate(new Date(value))}T00:00:00Z`);
    const today = Date.parse(`${libraryDate(from)}T00:00:00Z`);

    return Math.round((target - today) / 86_400_000);
}
