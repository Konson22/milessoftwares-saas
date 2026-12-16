import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Search, X } from 'lucide-react';
import { useState } from 'react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';

/**
 * Petrol's tables: one look everywhere (the .data-table rules in app.css),
 * scrolling sideways on small screens. Mark number columns with `num`.
 */
export function DataTable({
    className,
    wrapperClassName,
    ...props
}: ComponentProps<'table'> & { wrapperClassName?: string }) {
    return (
        <div
            data-slot="data-table"
            className={cn('w-full overflow-x-auto', wrapperClassName)}
        >
            <table className={cn('data-table', className)} {...props} />
        </div>
    );
}

export function Th({
    num,
    className,
    ...props
}: ComponentProps<'th'> & { num?: boolean }) {
    return <th className={cn(num && 'num', className)} {...props} />;
}

export function Td({
    num,
    className,
    ...props
}: ComponentProps<'td'> & { num?: boolean }) {
    return <td className={cn(num && 'num', className)} {...props} />;
}

/** A full-width row for "nothing here", with an optional way forward. */
export function TableEmpty({
    colSpan,
    children,
    action,
}: {
    colSpan: number;
    children: ReactNode;
    action?: ReactNode;
}) {
    return (
        <tr>
            <td
                colSpan={colSpan}
                className="h-24 text-center text-sm text-muted-foreground"
            >
                {children}
                {action && <div className="mt-3">{action}</div>}
            </td>
        </tr>
    );
}

/**
 * The bar above a table: search on the left, filters next to it, a clear
 * button when anything is set, and the table's own actions on the right.
 */
export function TableToolbar({
    search,
    filters,
    actions,
    onClear,
    className,
}: {
    /** A SearchInput, or input props for a live (unsubmitted) search box. */
    search?: ReactNode | ComponentProps<'input'>;
    filters?: ReactNode;
    actions?: ReactNode;
    /** Shown when something is filtered. */
    onClear?: () => void;
    className?: string;
}) {
    return (
        <div
            data-slot="table-toolbar"
            className={cn(
                'flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2 print:hidden',
                className,
            )}
        >
            <div className="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                {isInputProps(search) ? (
                    <div className="relative w-full sm:w-64">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden
                        />
                        <Input
                            type="search"
                            placeholder="Search…"
                            aria-label="Search"
                            {...search}
                            className={cn('pl-8', search.className)}
                        />
                    </div>
                ) : (
                    search
                )}
                {filters}
                {onClear && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={onClear}
                    >
                        <X aria-hidden />
                        Clear
                    </Button>
                )}
            </div>
            {actions && (
                <div className="flex flex-wrap items-center gap-2">
                    {actions}
                </div>
            )}
        </div>
    );
}

/**
 * A compact select for toolbars: the first option means "all", and a
 * chosen filter shows in the primary colour so it is easy to spot.
 */
export function SelectFilter({
    label,
    value,
    onChange,
    options,
    all,
    className,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    options: { value: string; label: string }[];
    all: string;
    className?: string;
}) {
    return (
        <select
            aria-label={label}
            value={value}
            onChange={(event) => onChange(event.target.value)}
            className={cn(
                'h-8 border border-input bg-card px-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring',
                value !== '' && 'border-primary font-medium text-primary',
                className,
            )}
        >
            <option value="">{all}</option>
            {options.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </select>
    );
}

function isInputProps(value: unknown): value is ComponentProps<'input'> {
    return (
        typeof value === 'object' &&
        value !== null &&
        !('$$typeof' in value) &&
        !Array.isArray(value)
    );
}

/**
 * A search box that asks the server on Enter (and when emptied), for lists
 * filtered by the server.
 */
export function SearchInput({
    initial,
    onSearch,
    placeholder = 'Search…',
    label = 'Search',
    className,
}: {
    initial: string;
    onSearch: (q: string) => void;
    placeholder?: string;
    label?: string;
    className?: string;
}) {
    const [value, setValue] = useState(initial);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        onSearch(value.trim());
    };

    return (
        <form
            onSubmit={submit}
            role="search"
            className={cn('relative w-full sm:w-64', className)}
        >
            <Search
                className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                aria-hidden
            />
            <Input
                type="search"
                value={value}
                onChange={(event) => {
                    setValue(event.target.value);
                    if (event.target.value === '' && initial !== '') {
                        onSearch('');
                    }
                }}
                placeholder={placeholder}
                aria-label={label}
                className="pl-8"
            />
        </form>
    );
}

/** The Laravel paginator fields the footer needs. */
export type Paginated = {
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

/** Under a paged table: which rows are shown, and previous / next. */
export function Pagination({
    page,
    noun = 'row',
}: {
    page: Paginated;
    noun?: string;
}) {
    if (page.total === 0) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t px-3 py-2 text-xs text-muted-foreground print:hidden">
            <span className="tabular-nums">
                {page.last_page > 1
                    ? `${page.from}–${page.to} of ${page.total.toLocaleString()} ${noun}s`
                    : `${page.total.toLocaleString()} ${noun}${page.total === 1 ? '' : 's'}`}
            </span>
            {page.last_page > 1 && (
                <div className="flex items-center gap-1">
                    <PageLink href={page.prev_page_url} label="Previous page">
                        <ChevronLeft />
                    </PageLink>
                    <span className="px-2 tabular-nums">
                        Page {page.current_page} of {page.last_page}
                    </span>
                    <PageLink href={page.next_page_url} label="Next page">
                        <ChevronRight />
                    </PageLink>
                </div>
            )}
        </div>
    );
}

function PageLink({
    href,
    label,
    children,
}: {
    href: string | null;
    label: string;
    children: ReactNode;
}) {
    return href ? (
        <Button variant="outline" size="icon" className="size-7" asChild>
            <Link href={href} preserveScroll aria-label={label}>
                {children}
            </Link>
        </Button>
    ) : (
        <Button
            variant="outline"
            size="icon"
            className="size-7"
            disabled
            aria-label={label}
        >
            {children}
        </Button>
    );
}
