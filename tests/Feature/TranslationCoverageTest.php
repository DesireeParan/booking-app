<?php

use App\Enums\Locale;

/**
 * Collect every string the rendered components ask for by key.
 *
 * The components call `t('...')`, so the keys can be read straight out of
 * the files. A key added to a component without a line to back it would
 * otherwise show up as untranslated English in Filipino, which no other
 * test would notice.
 *
 * Both the public pages and the member's own pages are scanned: a member
 * reading the site in Filipino is owed the same complete translation a
 * visitor is, and the two share the component folder anyway.
 *
 * @return list<string>
 */
function guestTranslationKeys(): array
{
    $roots = [
        resource_path('js/pages/guest'),
        resource_path('js/pages/my'),
        resource_path('js/pages/books'),
        resource_path('js/components'),
    ];

    $files = [
        resource_path('js/layouts/GuestLayout.vue'),
        resource_path('js/layouts/MemberLayout.vue'),
        resource_path('js/pages/Dashboard.vue'),
    ];

    foreach ($roots as $root) {
        if (! is_dir($root)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'vue') {
                $files[] = $file->getPathname();
            }
        }
    }

    $keys = [];

    foreach ($files as $file) {
        $source = (string) file_get_contents($file);

        preg_match_all("/\bt\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $matches);

        foreach ($matches[1] as $key) {
            $keys[] = str_replace("\\'", "'", $key);
        }
    }

    // The opening hours are translated from a data array rather than from a
    // literal call, so they are named here to keep them covered.
    $keys = [
        ...$keys,
        'Monday to Friday',
        'Saturday',
        'Sunday',
        'Closed',
        '9:00 – 19:00',
        '9:00 – 17:00',
    ];

    return array_values(array_unique($keys));
}

test('every string the guest pages render has a line in both languages', function (string $locale) {
    $keys = guestTranslationKeys();

    expect($keys)->not->toBeEmpty();

    $lines = require lang_path($locale.'/ui.php');

    $missing = array_values(array_filter(
        $keys,
        fn (string $key): bool => ! array_key_exists($key, $lines),
    ));

    expect($missing)->toBe([], "These keys have no line in {$locale}/ui.php: ".implode(' | ', $missing));
})->with([
    'English' => Locale::En->value,
    'Filipino' => Locale::Fil->value,
]);

test('the two languages carry exactly the same keys', function () {
    $en = array_keys(require lang_path('en/ui.php'));
    $fil = array_keys(require lang_path('fil/ui.php'));

    sort($en);
    sort($fil);

    expect($fil)->toBe($en);
});

test('the Filipino lines are actually translated, not copied English', function () {
    $en = require lang_path('en/ui.php');
    $fil = require lang_path('fil/ui.php');

    // Some lines are the same in both languages on purpose: an address, a
    // clock time, a word English and Filipino share. The rest must differ,
    // so a forgotten translation cannot hide behind the English text.
    $sameOnPurpose = [
        'ISBN',
        'Menu',
        'Barcode',
        'Availability',
        'A–Z',
        '© :year :library',
        '9:00 – 19:00',
        '9:00 – 17:00',
        '(02) 8641 1000',
        'library@pasigcity.gov.ph',
    ];

    $untranslated = [];

    foreach ($en as $key => $line) {
        if (in_array($key, $sameOnPurpose, true)) {
            continue;
        }

        if (($fil[$key] ?? null) === $line) {
            $untranslated[] = $key;
        }
    }

    expect($untranslated)->toBe([], 'These lines are still English in fil/ui.php: '.implode(' | ', $untranslated));
});
