<?php

use App\Models\Category;

test('the category factory keeps working past the number of fixed name pairs', function () {
    $categories = Category::factory()->count(12)->create();

    expect($categories)->toHaveCount(12)
        ->and($categories->every(fn (Category $category): bool => filled($category->name['en']) && filled($category->name['fil'])))->toBeTrue();
});

test('the category factory goes round the English and Filipino pairs in order', function () {
    $names = Category::factory()->count(7)->create()->map(fn (Category $category): array => $category->name);

    // Seven in a row must contain the whole cycle of five, with the first two repeated.
    expect($names->pluck('en')->unique())->toHaveCount(5)
        ->and($names[5])->toBe($names[0])
        ->and($names[6])->toBe($names[1]);
});
