<?php

use App\Actions\BorrowBook;
use App\Enums\CopyStatus;
use App\Exceptions\CopyNotAvailable;
use App\Models\BookCopy;
use App\Models\Loan;
use App\Models\User;

/*
| These tests do NOT prove that lockForUpdate() stops two simultaneous
| check-outs. The suite runs on in-memory SQLite, which ignores row locks, on a
| single connection, inside one PHP process. A real parallel test needs
| PostgreSQL and two database connections running at the same moment.
|
| What they do prove is the other half of the guarantee: the action trusts the
| database, never the model it was handed.
*/

test('the second borrow of the same copy is refused and only one loan exists', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $copy = BookCopy::factory()->available()->create();

    $loan = app(BorrowBook::class)->handle($first, $copy);

    expect($loan->user_id)->toBe($first->id);

    expect(fn () => app(BorrowBook::class)->handle($second, $copy))
        ->toThrow(CopyNotAvailable::class);

    expect(Loan::query()->where('book_copy_id', $copy->id)->count())->toBe(1)
        ->and($copy->fresh()->status)->toBe(CopyStatus::OnLoan);
});

test('a stale copy model that still says available is refused because the copy is re-read', function () {
    $member = User::factory()->create();
    $stale = BookCopy::factory()->available()->create();

    // Somebody else checks the copy out after $stale was loaded.
    BookCopy::query()->whereKey($stale->id)->update(['status' => CopyStatus::OnLoan]);

    expect($stale->status)->toBe(CopyStatus::Available);

    expect(fn () => app(BorrowBook::class)->handle($member, $stale))
        ->toThrow(CopyNotAvailable::class);

    expect(Loan::query()->count())->toBe(0);
});
