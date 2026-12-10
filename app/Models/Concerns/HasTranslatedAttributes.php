<?php

namespace App\Models\Concerns;

/**
 * Reads a translated JSON column in the language the request is running in.
 *
 * Translated columns are cast to 'array' and hold one entry per locale, for
 * example {"en": "History", "fil": "Kasaysayan"}. Content is not always
 * translated into every language, so English is the fallback.
 */
trait HasTranslatedAttributes
{
    /**
     * Get a translated attribute in the current locale, falling back to English.
     */
    public function translated(string $attribute): ?string
    {
        $value = $this->getAttribute($attribute);

        if (! is_array($value)) {
            return $value;
        }

        return $value[app()->getLocale()] ?? $value['en'] ?? null;
    }
}
