import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Amount } from '@/components/amount';
import { index, show, update } from '@/routes/grants/layouts';

type Line = {
    category: string;
    budgetMinor: number | null;
    periodMinor: number | null;
    toDateMinor: number | null;
    varianceMinor: number | null;
    spent: string | null;
    budgetBooksMinor: number | null;
    periodBooksMinor: number | null;
    toDateBooksMinor: number | null;
    varianceBooksMinor: number | null;
};

type Props = {
    grant: {
        id: string;
        code: string;
        title: string;
        donor: string;
        currency: string;
    };
    layout: {
        id: string;
        name: string;
        rows: { category: string; accountIds: string[]; budget: string }[];
    };
    accounts: { id: string; label: string }[];
    books: string;
    from: string;
    to: string;
    rows: Line[];
    total: Line;
    grantCurrency: string | null;
};

/**
 * One layout over a period: the donor's categories with budget, period,
 * cumulative, variance and % spent, in the grant's currency and the books',
 * with Excel and PDF downloads; below, the layout itself.
 */
export default function GrantLayout({
    grant,
    layout,
    accounts,
    books,
    from,
    to,
    rows,
    total,
    grantCurrency,
}: Props) {
    const [edited, setEdited] = useState(layout.rows);
    const both = grantCurrency !== null;
    const query = (extra: string) =>
        `${show(layout.id).url}?from=${from}&to=${to}${extra}`;

    return (
        <>
            <Head title={`${layout.name} ${grant.code}`} />
            <PageHeader
                title={layout.name}
                description={`${grant.code} · ${grant.title} · ${grant.donor} · ${from} to ${to}`}
                actions={
                    <Link
                        href={index(grant.id)}
                        className="text-sm text-primary hover:underline print:hidden"
                    >
                        All layouts
                    </Link>
                }
            />
            <Panel className="mb-3">
                <PanelHeader
                    title="Report"
                    description={
                        both
                            ? `In ${grant.currency} (the grant's) and ${books} (the books').`
                            : `In ${books}.`
                    }
                />
                <div className="flex flex-wrap items-end gap-3 px-3 pb-3 print:hidden">
                    <Form {...show.form(layout.id)} className="flex gap-2">
                        <input type="date" name="from" defaultValue={from} />
                        <input type="date" name="to" defaultValue={to} />
                        <Button type="submit" variant="outline">
                            Show
                        </Button>
                    </Form>
                    <a
                        className="text-sm text-primary hover:underline"
                        href={query('&export=xlsx')}
                    >
                        Excel
                    </a>
                    <a
                        className="text-sm text-primary hover:underline"
                        href={query('&export=pdf')}
                    >
                        PDF
                    </a>
                </div>
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Category</TableHead>
                                <TableHead className="text-right">
                                    Budget ({grant.currency})
                                </TableHead>
                                <TableHead className="text-right">
                                    Period
                                </TableHead>
                                <TableHead className="text-right">
                                    Cumulative
                                </TableHead>
                                <TableHead className="text-right">
                                    Variance
                                </TableHead>
                                <TableHead className="text-right">
                                    % spent
                                </TableHead>
                                {both && (
                                    <>
                                        <TableHead className="text-right">
                                            Budget ({books})
                                        </TableHead>
                                        <TableHead className="text-right">
                                            Period ({books})
                                        </TableHead>
                                        <TableHead className="text-right">
                                            Cumulative ({books})
                                        </TableHead>
                                        <TableHead className="text-right">
                                            Variance ({books})
                                        </TableHead>
                                    </>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((row) => (
                                <LayoutRow
                                    key={row.category}
                                    row={row}
                                    both={both}
                                    currency={grant.currency}
                                />
                            ))}
                        </TableBody>
                        <TableFooter>
                            <LayoutRow
                                row={total}
                                both={both}
                                currency={grant.currency}
                                bold
                            />
                        </TableFooter>
                    </Table>
                </div>
            </Panel>
            <Panel>
                <PanelHeader
                    title="Categories"
                    description={`Which accounts make up each category, and its approved budget in ${grant.currency}. Each account belongs to one category.`}
                />
                <PanelBody>
                    <Form {...update.form(layout.id)} className="grid gap-3">
                        {({ errors, processing }) => (
                            <>
                                <input
                                    name="name"
                                    defaultValue={layout.name}
                                    aria-label="Layout name"
                                />
                                {edited.map((row, index) => (
                                    <div
                                        key={index}
                                        className="grid gap-2 sm:grid-cols-[1fr_2fr_10rem]"
                                    >
                                        <input
                                            name={`rows[${index}][category]`}
                                            defaultValue={row.category}
                                            aria-label="Category"
                                        />
                                        <select
                                            multiple
                                            name={`rows[${index}][account_ids][]`}
                                            defaultValue={row.accountIds}
                                            aria-label="Accounts"
                                        >
                                            {accounts.map((account) => (
                                                <option
                                                    key={account.id}
                                                    value={account.id}
                                                >
                                                    {account.label}
                                                </option>
                                            ))}
                                        </select>
                                        <input
                                            name={`rows[${index}][budget]`}
                                            defaultValue={row.budget}
                                            inputMode="decimal"
                                            aria-label="Budget"
                                            className="text-right tabular-nums"
                                        />
                                    </div>
                                ))}
                                {errors.rows && (
                                    <p className="text-sm text-destructive">
                                        {errors.rows}
                                    </p>
                                )}
                                <div className="flex gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() =>
                                            setEdited([
                                                ...edited,
                                                {
                                                    category: '',
                                                    accountIds: [],
                                                    budget: '',
                                                },
                                            ])
                                        }
                                    >
                                        Add a category
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        Save
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </PanelBody>
            </Panel>
        </>
    );
}

function LayoutRow({
    row,
    both,
    currency,
    bold = false,
}: {
    row: Line | Props['total'];
    both: boolean;
    currency: string;
    bold?: boolean;
}) {
    const cell = `text-right${bold ? ' font-semibold' : ''}`;

    return (
        <TableRow>
            <TableCell className={bold ? 'font-semibold' : undefined}>
                {row.category}
            </TableCell>
            <TableCell className={cell}>
                <Amount
                    minor={row.budgetMinor ?? 0}
                    currency={currency}
                    blankZero
                />
            </TableCell>
            <TableCell className={cell}>
                <Amount
                    minor={row.periodMinor ?? 0}
                    currency={currency}
                    blankZero
                />
            </TableCell>
            <TableCell className={cell}>
                <Amount
                    minor={row.toDateMinor ?? 0}
                    currency={currency}
                    blankZero
                />
            </TableCell>
            <TableCell className={cell}>
                <Amount
                    minor={row.varianceMinor ?? 0}
                    currency={currency}
                    blankZero
                />
            </TableCell>
            <TableCell className={cell}>{row.spent ?? ''}</TableCell>
            {both && (
                <>
                    <TableCell className={cell}>
                        <Amount minor={row.budgetBooksMinor ?? 0} blankZero />
                    </TableCell>
                    <TableCell className={cell}>
                        <Amount minor={row.periodBooksMinor ?? 0} blankZero />
                    </TableCell>
                    <TableCell className={cell}>
                        <Amount minor={row.toDateBooksMinor ?? 0} blankZero />
                    </TableCell>
                    <TableCell className={cell}>
                        <Amount minor={row.varianceBooksMinor ?? 0} blankZero />
                    </TableCell>
                </>
            )}
        </TableRow>
    );
}
