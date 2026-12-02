<?php

namespace App\Policies;

use App\Models\Book;
use App\Models\User;

class BookPolicy
{
    /**
     * Anyone signed in may browse the catalogue.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Anyone signed in may open a book.
     */
    public function view(User $user, Book $book): bool
    {
        return true;
    }

    /**
     * Only staff may add a book to the catalogue.
     */
    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    /**
     * Only staff may change a book's details.
     */
    public function update(User $user, Book $book): bool
    {
        return $user->isStaff();
    }

    /**
     * Only staff may remove a book from the catalogue.
     */
    public function delete(User $user, Book $book): bool
    {
        return $user->isStaff();
    }
}
