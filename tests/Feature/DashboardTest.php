<?php

use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('a guest is sent to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('the summary counts what the member has out, late, and waiting', function () {
    $member = User::factory()->create();

    Loan::factory()->for($member)->active()->count(2)->create();
    Loan::factory()->for($member)->overdue()->create();
    Loan::factory()->for($member)->returned()->create();

    Reservation::factory()->for($member)->ready()->create();
    Reservation::factory()->for($member)->waiting()->count(2)->create();

    $this->actingAs($member)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            // Three are still out: the two active and the overdue one.
            ->where('summary.on_loan', 3)
            ->where('summary.overdue', 1)
            ->where('summary.ready', 1)
            ->where('summary.waiting', 2));
});

test('the summary adds up only the fines that are still unpaid', function () {
    $member = User::factory()->create();

    $unpaid = Loan::factory()->for($member)->overdue()->create();
    $alsoUnpaid = Loan::factory()->for($member)->overdue()->create();
    $settled = Loan::factory()->for($member)->returned()->create();

    Fine::factory()->for($unpaid)->unpaid()->create(['amount' => 30.00]);
    Fine::factory()->for($alsoUnpaid)->unpaid()->create(['amount' => 12.50]);
    Fine::factory()->for($settled)->paid()->create(['amount' => 99.00]);

    $this->actingAs($member)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('summary.fines_owed', fn (string $owed): bool => (float) $owed === 42.50));
});

test('another member\'s loans and reservations are not counted or shown', function () {
    $member = User::factory()->create();
    $otherMember = User::factory()->create();

    $theirCopy = BookCopy::factory()
        ->for(Book::factory()->create(['title' => 'Somebody Else Book']))
        ->create();

    Loan::factory()->for($otherMember)->for($theirCopy, 'bookCopy')->active()->create();
    Reservation::factory()
        ->for($otherMember)
        ->for(Book::factory()->create(['title' => 'Somebody Else Hold']))
        ->waiting()
        ->create();

    $this->actingAs($member)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('summary.on_loan', 0)
            ->where('summary.waiting', 0)
            ->has('loans.data', 0)
            ->has('reservations.data', 0))
        ->assertDontSee('Somebody Else Book')
        ->assertDontSee('Somebody Else Hold');
});

test('the loans shown are the ones due soonest, and only a few of them', function () {
    $member = User::factory()->create();

    // Created out of order, so passing can only come from the ordering.
    $later = Loan::factory()->for($member)->create([
        'borrowed_at' => now()->subDay(),
        'due_at' => now()->addDays(20),
        'returned_at' => null,
    ]);
    $soonest = Loan::factory()->for($member)->create([
        'borrowed_at' => now()->subDay(),
        'due_at' => now()->addDays(2),
        'returned_at' => null,
    ]);
    Loan::factory()->for($member)->count(4)->create([
        'borrowed_at' => now()->subDay(),
        'due_at' => now()->addDays(10),
        'returned_at' => null,
    ]);

    $this->actingAs($member)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            // Six are out; the overview previews three and says six.
            ->where('summary.on_loan', 6)
            ->has('loans.data', 3)
            ->where('loans.data.0.id', $soonest->id)
            // The one due in twenty days is not among the first three.
            ->where('loans.data', fn ($loans): bool => ! collect($loans)
                ->pluck('id')
                ->contains($later->id)));
});

test('a returned loan is not previewed as something still out', function () {
    $member = User::factory()->create();

    Loan::factory()->for($member)->returned()->create();

    $this->actingAs($member)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('summary.on_loan', 0)
            ->has('loans.data', 0));
});

test('a reservation ready to collect is previewed before one still waiting', function () {
    $member = User::factory()->create();

    // The waiting one is made first, so order by age alone would put it first.
    Reservation::factory()->for($member)->waiting()->create();
    $ready = Reservation::factory()->for($member)->ready()->create();

    $this->actingAs($member)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('reservations.data', 2)
            ->where('reservations.data.0.id', $ready->id)
            ->where('reservations.data.0.status', 'ready'));
});

test('finished reservations are left off the overview', function () {
    $member = User::factory()->create();

    Reservation::factory()->for($member)->create(['status' => 'fulfilled']);
    Reservation::factory()->for($member)->create(['status' => 'cancelled']);
    Reservation::factory()->for($member)->create(['status' => 'expired']);

    $this->actingAs($member)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('reservations.data', 0)
            ->where('summary.ready', 0)
            ->where('summary.waiting', 0));
});

test('a waiting reservation is told its place in the queue', function () {
    $book = Book::factory()->create();

    $first = Reservation::factory()->for(User::factory())->for($book)->waiting()->create();
    $second = Reservation::factory()->for(User::factory())->for($book)->waiting()->create();

    $this->actingAs($second->user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('reservations.data.0.queue_position', 2));

    $this->actingAs($first->user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('reservations.data.0.queue_position', 1));
});

/**
 * Count the queries the overview runs for a member with `$rows` loans and
 * `$rows` reservations.
 */
function dashboardQueryCount(object $test, int $rows): int
{
    $member = User::factory()->create();

    foreach (range(1, $rows) as $ignored) {
        Loan::factory()
            ->for($member)
            ->for(
                BookCopy::factory()->for(Book::factory()->create())->create(),
                'bookCopy',
            )
            ->active()
            ->create();

        Reservation::factory()
            ->for($member)
            ->for(Book::factory()->create())
            ->waiting()
            ->create();
    }

    $test->actingAs($member);

    DB::enableQueryLog();
    // The log accumulates across calls, so a second measurement in the same
    // test would otherwise count the first one's queries too.
    DB::flushQueryLog();

    // Reading the nested relations is what makes the count meaningful: were
    // any of them lazy, touching them here would fire the extra queries.
    $test->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->whereNot('loans.data.0.title', null)
            ->whereNot('reservations.data.0.title', null));

    $count = count(DB::getQueryLog());

    DB::disableQueryLog();

    return $count;
}

test('the overview costs the same whether the member has three books or thirty', function () {
    // The property worth pinning is that the cost is *flat*: a member with a
    // long history must not pay for it. Asserting a bare number instead would
    // pass just as happily with one query per row at a small fixture size.
    $small = dashboardQueryCount($this, 3);
    $large = dashboardQueryCount($this, 30);

    expect($large)->toBe($small);

    // And the flat cost is a handful of queries, not a hundred: the two
    // previews with their eager loads, the five summary aggregates, and the
    // renewal check LoanResource runs per previewed loan — which is bounded
    // by the preview size, not by the library.
    expect($small)->toBeLessThan(25);
});
