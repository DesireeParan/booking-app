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

    return { t, locale, formatDate };
}
