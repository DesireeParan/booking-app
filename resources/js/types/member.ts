/**
 * The shapes the member's own pages are given.
 *
 * Each one mirrors a Resource on the server, field for field. Everything a
 * page has to show is already decided there — whether a loan is overdue,
 * whether it can be renewed, and why not — so nothing on this side re-derives
 * a rule and risks disagreeing with the server that enforces it.
 */

import type { PublicBook } from '@/types/catalogue';

/**
 * A fine standing against a loan, as LoanResource sends it.
 *
 * The amount is a string because it is a decimal: sending it as a number
 * would hand it to a float somewhere between here and the screen.
 */
export type LoanFine = {
    amount: string;
    paid: boolean;
};

/** One of the member's loans, as LoanResource sends it. */
export type MemberLoan = {
    id: number;
    title: string | null;
    authors: string[];
    barcode: string;
    borrowed_at: string;
    due_at: string;
    returned_at: string | null;
    renewals: number;
    is_overdue: boolean;
    days_overdue: number;
    can_renew: boolean;
    /** Why renewal is refused, in the member's language. Null when it is not. */
    renewal_refusal: string | null;
    fine: LoanFine | null;
};

/** The statuses a reservation can be in, as the server's enum spells them. */
export type ReservationStatus =
    | 'waiting'
    | 'ready'
    | 'fulfilled'
    | 'cancelled'
    | 'expired';

/** One of the member's reservations, as ReservationResource sends it. */
export type MemberReservation = {
    id: number;
    title: string | null;
    category: string | null;
    status: ReservationStatus;
    /** Place in the queue while waiting; null once the copy is held or gone. */
    queue_position: number | null;
    notified_at: string | null;
    /** When a held copy goes back on the shelf. Null unless it is held. */
    expires_at: string | null;
};

/**
 * The status a physical copy is in, as the server's CopyStatus enum spells
 * it. A member sees these on a book's page; a guest never does.
 */
export type CopyStatus =
    | 'available'
    | 'on_loan'
    | 'on_hold'
    | 'lost'
    | 'damaged';

/**
 * One physical copy, as BookDetailResource sends it to a signed-in member.
 *
 * The public resource carries no copies at all, which is why the guest pages
 * cannot show a barcode even by mistake. This shape is the member's view.
 */
export type BookCopy = {
    id: number;
    barcode: string;
    status: CopyStatus;
};

/**
 * A book on the member's catalogue page.
 *
 * `BookResource` and `PublicBookResource` send the same fields for a list
 * card — what an account adds is on the book's own page, not in the grid —
 * so this is an alias rather than a copy. Writing the fields out twice
 * would let the two drift apart silently, and it is this sameness that
 * lets the member grid reuse `BookCard`.
 */
export type MemberBook = PublicBook;

/** A book's own page, as BookDetailResource sends it to a member. */
export type MemberBookDetail = MemberBook & {
    description: string | null;
    isbn: string | null;
    published_year: number | null;
    cover_path: string | null;
    copies: BookCopy[];
};

/** The filters /my/loans accepts, echoed back by the controller. */
export type LoanFilters = {
    status: 'active' | 'returned' | 'overdue' | null;
};

/** The filters /my/reservations accepts, echoed back by the controller. */
export type ReservationFilters = {
    status: 'all' | null;
};
