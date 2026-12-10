/**
 * The shape PublicBookResource sends for a book in a list.
 *
 * It deliberately has no `copies`: the public resource does not send one, and
 * a page typed against this cannot read barcodes even by mistake.
 */
export type PublicBook = {
    id: number;
    title: string;
    category: string | null;
    authors: string[];
    copies_count: number;
    available_copies_count: number;
};

/**
 * The shape PublicBookDetailResource sends for a single book.
 */
export type PublicBookDetail = PublicBook & {
    description: string | null;
    isbn: string | null;
    published_year: number | null;
    cover_path: string | null;
};

export type Category = {
    id: number;
    name: string | null;
    /** How many titles sit in this category. Absent where the page does not need it. */
    books_count?: number;
};

export type CatalogueFilters = {
    search: string | null;
    category: number | null;
    available: boolean | null;
    sort: string | null;
};

/**
 * Laravel's pagination payload, as the resource collection sends it.
 *
 * The `links` array carries HTML-escaped labels such as `&laquo; Previous`,
 * which would have to be rendered as raw HTML and could not be translated.
 * The pages build their own controls from `current_page` and `last_page`
 * instead, so the wording comes from the language files.
 */
export type Paginated<T> = {
    data: T[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
};
