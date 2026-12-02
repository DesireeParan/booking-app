<?php

namespace Database\Seeders;

use App\Enums\CopyStatus;
use App\Enums\Role;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * Puts the catalogue into motion: loans that are active, overdue and returned,
 * the fines owed on them, and two reservation queues. Copy statuses are set to
 * match their loans so the demo data never contradicts itself.
 */
class CirculationSeeder extends Seeder
{
    /**
     * The daily charge applied to an overdue loan.
     *
     * Hardcoded here on purpose: the real calculation is Phase 2 business
     * logic and does not belong in a seeder.
     */
    private const FINE_PER_DAY_LATE = 10;

    /**
     * Run the database seeds.
     *
     * Requires UserSeeder and CatalogueSeeder to have run first.
     */
    public function run(): void
    {
        $member = User::where('email', 'member@library.test')->firstOrFail();
        $miguel = User::where('email', 'miguel@library.test')->firstOrFail();

        $this->lendActiveCopy($member);
        $overdueLoan = $this->lendOverdueCopy($member);
        $this->lendActiveCopy($miguel);

        Fine::factory()->unpaid()->for($overdueLoan)->create([
            'amount' => $overdueLoan->due_at->diffInDays(now()) * self::FINE_PER_DAY_LATE,
        ]);

        $returnedLoans = $this->otherMembers()->map(
            fn (User $user) => $this->lendAndTakeBack($user),
        );

        Fine::factory()->paid()->for($returnedLoans->first())->create([
            'amount' => 2 * self::FINE_PER_DAY_LATE,
        ]);

        $this->queueForFullyBorrowedBook();
        $this->holdCopyForReadyReservation();

        $this->loseACopy();
    }

    /**
     * Three members who are not the two known demo borrowers.
     *
     * @return Collection<int, User>
     */
    private function otherMembers(): Collection
    {
        return User::query()
            ->where('role', Role::Member)
            ->whereNotIn('email', ['member@library.test', 'miguel@library.test'])
            ->limit(3)
            ->get();
    }

    /**
     * Lend a free copy to a member and mark that copy as being out.
     */
    private function lendActiveCopy(User $user): Loan
    {
        $copy = $this->takeAvailableCopy();

        $loan = Loan::factory()->active()->for($user)->for($copy, 'bookCopy')->create();

        $copy->update(['status' => CopyStatus::OnLoan]);

        return $loan;
    }

    /**
     * Lend a free copy that is now past its due date, and mark the copy as out.
     */
    private function lendOverdueCopy(User $user): Loan
    {
        $copy = $this->takeAvailableCopy();

        $loan = Loan::factory()->overdue()->for($user)->for($copy, 'bookCopy')->create();

        $copy->update(['status' => CopyStatus::OnLoan]);

        return $loan;
    }

    /**
     * Record a loan that has already come back, leaving the copy on the shelf.
     */
    private function lendAndTakeBack(User $user): Loan
    {
        $copy = $this->takeAvailableCopy();

        return Loan::factory()->returned()->for($user)->for($copy, 'bookCopy')->create();
    }

    /**
     * Find a book whose copies are all out, and leave two members queueing for it.
     */
    private function queueForFullyBorrowedBook(): void
    {
        $book = Book::query()
            ->withCount('copies')
            ->whereDoesntHave('copies', fn ($query) => $query->whereHas('loans'))
            ->orderBy('copies_count')
            ->firstOrFail();

        // Someone has to be holding each copy, otherwise the book would not
        // be fully borrowed and nobody would need to queue for it.
        foreach ($book->copies as $copy) {
            Loan::factory()
                ->active()
                ->for(User::where('role', Role::Member)->inRandomOrder()->firstOrFail())
                ->for($copy, 'bookCopy')
                ->create();

            $copy->update(['status' => CopyStatus::OnLoan]);
        }

        $borrowers = User::query()
            ->where('role', Role::Member)
            ->inRandomOrder()
            ->limit(2)
            ->get();

        foreach ($borrowers as $borrower) {
            Reservation::factory()->waiting()->for($book)->for($borrower)->create();
        }
    }

    /**
     * Hold one copy at the desk for a member who has been told it is ready.
     */
    private function holdCopyForReadyReservation(): void
    {
        $copy = $this->takeAvailableCopy();

        $copy->update(['status' => CopyStatus::OnHold]);

        Reservation::factory()
            ->ready()
            ->for($copy->book)
            ->for(User::where('role', Role::Member)->inRandomOrder()->firstOrFail())
            ->create();
    }

    /**
     * Mark a single copy as missing from the shelf.
     */
    private function loseACopy(): void
    {
        $this->takeAvailableCopy()->update(['status' => CopyStatus::Lost]);
    }

    /**
     * Grab a copy that is on the shelf and not already spoken for.
     */
    private function takeAvailableCopy(): BookCopy
    {
        return BookCopy::query()
            ->where('status', CopyStatus::Available)
            ->whereDoesntHave('loans')
            ->inRandomOrder()
            ->firstOrFail();
    }
}
