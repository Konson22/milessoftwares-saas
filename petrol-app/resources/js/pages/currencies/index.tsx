import { Form, Head } from '@inertiajs/react';
import { BookOpen, Coins, Pencil, Plus, Store } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelHeader } from '@miles/ui/components/panel';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { AppDialog } from '@/components/dialogs';
import { Field } from '@/components/field';

type Row = {
    id: string;
    code: string;
    name: string;
    symbol: string;
    decimals: number;
    active: boolean;
    createdBy: string | null;
    createdAt: string | null;
};

function Pill({
    tone,
    children,
}: {
    tone: 'success' | 'info' | 'neutral';
    children: ReactNode;
}) {
    const tones = {
        success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        info: 'bg-blue-50 text-blue-700 ring-blue-200',
        neutral: 'bg-slate-100 text-slate-600 ring-slate-200',
    } as const;
    const dots = {
        success: 'bg-emerald-500',
        info: 'bg-blue-500',
        neutral: 'bg-slate-400',
    } as const;
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                tones[tone],
            )}
        >
            <span
                aria-hidden
                className={cn('size-1.5 rounded-full', dots[tone])}
            />
            {children}
        </span>
    );
}

/**
 * The company's currency catalog, and which of them this station takes.
 * Cash stays in the currency it was received in; nothing converts it.
 */
export default function Currencies({
    catalog,
    accepted,
    books,
    canManage,
    canEnable,
}: {
    catalog: Row[];
    accepted: string[];
    books: string;
    canManage: boolean;
    canEnable: boolean;
}) {
    const [editing, setEditing] = useState<Row | null>(null);
    const [adding, setAdding] = useState(false);
    const [station, setStation] = useState<string[]>(accepted);
    const changed =
        station.length !== accepted.length ||
        station.some((code) => !accepted.includes(code));

    const active = catalog.filter((row) => row.active);
    const toggle = (code: string) =>
        setStation((now) =>
            now.includes(code) ? now.filter((c) => c !== code) : [...now, code],
        );

    return (
        <>
            <Head title="Currencies" />
            <PageHeader
                title="Currencies"
                description="The company list, and which of them this station takes. Cash stays in the currency it was received in; nothing is converted."
                actions={
                    canManage ? (
                        <Button onClick={() => setAdding(true)}>
                            <Plus className="size-4" aria-hidden />
                            Add currency
                        </Button>
                    ) : undefined
                }
            />

            <div className="grid gap-3 sm:grid-cols-3">
                <StatCard
                    label="Books currency"
                    value={books}
                    hint="Always on at every station"
                    icon={BookOpen}
                    accent="blue"
                />
                <StatCard
                    label="Taken at this station"
                    value={accepted.length}
                    hint={accepted.join(' · ') || books}
                    icon={Store}
                    accent="emerald"
                />
                <StatCard
                    label="In the company list"
                    value={catalog.length}
                    hint={`${active.length} active`}
                    icon={Coins}
                    accent="slate"
                />
            </div>

            <Panel className="mt-4">
                <PanelHeader
                    title="Company currencies"
                    description={
                        canEnable
                            ? 'Tick the currencies this station takes, then save. A currency turned off still shows on old transactions.'
                            : undefined
                    }
                />
                <Form
                    id="station-currencies"
                    action="/petrol/currencies-station"
                    method="put"
                    options={{ preserveScroll: true }}
                >
                    <input type="hidden" name="enabled[]" value={books} />
                    {station
                        .filter((code) => code !== books)
                        .map((code) => (
                            <input
                                key={code}
                                type="hidden"
                                name="enabled[]"
                                value={code}
                            />
                        ))}
                </Form>
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b bg-slate-50 text-xs tracking-wide text-slate-600 uppercase">
                            <tr>
                                <th className="px-4 py-2.5 font-semibold">
                                    Currency
                                </th>
                                <th className="px-4 py-2.5 font-semibold">
                                    Symbol
                                </th>
                                <th className="px-4 py-2.5 font-semibold">
                                    Decimals
                                </th>
                                <th className="px-4 py-2.5 font-semibold">
                                    Company
                                </th>
                                <th className="px-4 py-2.5 font-semibold">
                                    This station
                                </th>
                                <th className="px-4 py-2.5">
                                    <span className="sr-only">Actions</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {catalog.map((row) => {
                                const isBooks = row.code === books;
                                const on =
                                    isBooks || station.includes(row.code);
                                return (
                                    <tr
                                        key={row.id}
                                        className={cn(
                                            'hover:bg-slate-50',
                                            !row.active && 'text-slate-500',
                                        )}
                                    >
                                        <td className="px-4 py-3">
                                            <div className="flex items-center gap-3">
                                                <span
                                                    className={cn(
                                                        'flex h-9 w-12 shrink-0 items-center justify-center rounded-md text-xs font-bold',
                                                        isBooks
                                                            ? 'bg-blue-700 text-white'
                                                            : 'bg-slate-900 text-white',
                                                    )}
                                                >
                                                    {row.code}
                                                </span>
                                                <div className="min-w-0">
                                                    <p className="font-medium text-slate-900">
                                                        {row.name}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {isBooks
                                                            ? 'Books currency'
                                                            : row.createdBy
                                                              ? `Added by ${row.createdBy}`
                                                              : 'Built in'}
                                                    </p>
                                                </div>
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 font-medium">
                                            {row.symbol}
                                        </td>
                                        <td className="px-4 py-3 tabular-nums">
                                            {row.decimals}
                                        </td>
                                        <td className="px-4 py-3">
                                            {row.active ? (
                                                <Pill tone="success">
                                                    Active
                                                </Pill>
                                            ) : (
                                                <Pill tone="neutral">
                                                    Inactive
                                                </Pill>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {canEnable && row.active ? (
                                                <label className="inline-flex cursor-pointer items-center gap-2">
                                                    <button
                                                        type="button"
                                                        role="switch"
                                                        aria-checked={on}
                                                        aria-label={`${row.code} taken at this station`}
                                                        disabled={isBooks}
                                                        onClick={() =>
                                                            toggle(row.code)
                                                        }
                                                        className={cn(
                                                            'relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors disabled:cursor-not-allowed',
                                                            on
                                                                ? 'bg-emerald-600'
                                                                : 'bg-slate-300',
                                                        )}
                                                    >
                                                        <span
                                                            className={cn(
                                                                'inline-block size-4 rounded-full bg-white shadow transition-transform',
                                                                on
                                                                    ? 'translate-x-4.5'
                                                                    : 'translate-x-0.5',
                                                            )}
                                                        />
                                                    </button>
                                                    <span className="text-xs text-slate-600">
                                                        {isBooks
                                                            ? 'Always'
                                                            : on
                                                              ? 'Taken'
                                                              : 'Off'}
                                                    </span>
                                                </label>
                                            ) : on && row.active ? (
                                                <Pill tone="info">Taken</Pill>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    —
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            {canManage && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        setEditing(row)
                                                    }
                                                >
                                                    <Pencil
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                    Edit
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
                {canEnable && (
                    <div className="flex flex-wrap items-center justify-end gap-3 border-t bg-slate-50 px-4 py-3">
                        {changed && (
                            <p className="text-xs text-amber-700">
                                Unsaved changes to this station.
                            </p>
                        )}
                        <Button
                            variant="outline"
                            disabled={!changed}
                            onClick={() => setStation(accepted)}
                        >
                            Undo
                        </Button>
                        <Button
                            type="submit"
                            form="station-currencies"
                            disabled={!changed}
                        >
                            Save station currencies
                        </Button>
                    </div>
                )}
            </Panel>

            <AppDialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
                icon={Pencil}
                title={editing ? `Edit ${editing.code}` : ''}
                description="Changes apply to every station. The code cannot change."
                maxWidth="lg"
            >
                {editing && (
                    <Form
                        action={`/petrol/currencies/${editing.id}`}
                        method="put"
                        options={{ preserveScroll: true }}
                        onSuccess={() => setEditing(null)}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="edit_name"
                                    label="Name"
                                    error={errors.name}
                                    className="sm:col-span-2"
                                >
                                    <Input
                                        id="edit_name"
                                        name="name"
                                        defaultValue={editing.name}
                                        required
                                    />
                                </Field>
                                <Field
                                    id="edit_symbol"
                                    label="Symbol"
                                    error={errors.symbol}
                                >
                                    <Input
                                        id="edit_symbol"
                                        name="symbol"
                                        defaultValue={editing.symbol}
                                        required
                                    />
                                </Field>
                                <Field
                                    id="edit_decimals"
                                    label="Decimals"
                                    error={errors.decimals}
                                >
                                    <Input
                                        id="edit_decimals"
                                        name="decimals"
                                        type="number"
                                        min={0}
                                        max={4}
                                        defaultValue={editing.decimals}
                                        required
                                    />
                                </Field>
                                <label className="flex items-center gap-2 text-sm sm:col-span-2">
                                    <input
                                        type="hidden"
                                        name="active"
                                        value={
                                            editing.code === books ? '1' : '0'
                                        }
                                    />
                                    <input
                                        type="checkbox"
                                        name="active"
                                        value="1"
                                        defaultChecked={editing.active}
                                        disabled={editing.code === books}
                                        className="size-4"
                                    />
                                    Active in the company
                                    {editing.code === books && (
                                        <span className="text-xs text-muted-foreground">
                                            (the books currency stays active)
                                        </span>
                                    )}
                                </label>
                                <div className="flex justify-end gap-2 border-t pt-4 sm:col-span-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setEditing(null)}
                                    >
                                        Cancel
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        Save
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>

            <AppDialog
                open={adding}
                onOpenChange={setAdding}
                icon={Plus}
                title="Add a currency"
                description="Use the three-letter ISO code. No exchange rate is invented; each currency keeps its own balances."
                maxWidth="lg"
            >
                {adding && (
                    <Form
                        action="/petrol/currencies"
                        method="post"
                        options={{ preserveScroll: true }}
                        onSuccess={() => setAdding(false)}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    id="code"
                                    label="Code"
                                    error={errors.code}
                                >
                                    <Input
                                        id="code"
                                        name="code"
                                        maxLength={3}
                                        placeholder="USD"
                                        className="uppercase"
                                        required
                                    />
                                </Field>
                                <Field
                                    id="name"
                                    label="Name"
                                    error={errors.name}
                                >
                                    <Input
                                        id="name"
                                        name="name"
                                        placeholder="US dollar"
                                        required
                                    />
                                </Field>
                                <Field
                                    id="symbol"
                                    label="Symbol"
                                    error={errors.symbol}
                                >
                                    <Input
                                        id="symbol"
                                        name="symbol"
                                        placeholder="$"
                                        required
                                    />
                                </Field>
                                <Field
                                    id="decimals"
                                    label="Decimals"
                                    error={errors.decimals}
                                >
                                    <Input
                                        id="decimals"
                                        name="decimals"
                                        type="number"
                                        min={0}
                                        max={4}
                                        defaultValue={2}
                                        required
                                    />
                                </Field>
                                <div className="flex justify-end gap-2 border-t pt-4 sm:col-span-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setAdding(false)}
                                    >
                                        Cancel
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        Add currency
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </AppDialog>
        </>
    );
}
