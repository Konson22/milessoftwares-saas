import { Form, Head, Link } from '@inertiajs/react';
import { Fragment } from 'react';
import { Amount } from '@/components/amount';
import { AssetLog } from '@/components/asset-log';
import type { AssetEventRow } from '@/components/asset-log';
import { Field, Select } from '@/components/field';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { useCan } from '@/lib/access';
import { useMoney } from '@/lib/format';
import { show as showBill } from '@/routes/bills';
import { dispose, revalue, transfer } from '@/routes/fixed-assets';
import { show as showJournal } from '@/routes/journals';

type Props = {
    asset: {
        id: string;
        number: string;
        name: string;
        category: string;
        accounts: { asset: string; accumulated: string; expense: string };
        acquiredOn: string;
        costMinor: number;
        residualMinor: number;
        openingDepreciationMinor: number;
        revaluedMinor: number;
        impairedMinor: number;
        surplusMinor: number;
        assignment: Assignment & {
            labels: { cost_centre?: string; project?: string; grant?: string };
        };
        accumulatedMinor: number;
        valueMinor: number;
        method: string;
        lifeMonths: number;
        rate: string | null;
        acquisition: { id: string; number: string } | null;
        bill: { id: string; number: string } | null;
        disposedOn: string | null;
        disposalProceedsMinor: number | null;
        disposalJournalId: string | null;
    };
    schedule: {
        month: string;
        amountMinor: number;
        valueMinor: number;
        posted: boolean;
    }[];
    adjustments: {
        id: string;
        kind: 'impairment' | 'revaluation' | 'transfer';
        adjustedOn: string;
        changeMinor: number;
        surplusMinor: number;
        lossMinor: number;
        valueAfterMinor: number | null;
        before: Assignment | null;
        after: Assignment | null;
        reason: string;
        journal: { id: string; number: string } | null;
    }[];
    events: AssetEventRow[];
    dimensions: {
        kind: string;
        label: string;
        options: { id: string; label: string }[];
    }[];
    banks: { id: string; label: string }[];
    today: string;
};

type Assignment = {
    tag: string | null;
    serial_number: string | null;
    location: string | null;
    custodian: string | null;
    cost_centre_id: string | null;
    project_id: string | null;
    grant_id: string | null;
};

const ASSIGNMENT_LABELS: Record<keyof Assignment, string> = {
    tag: 'Tag',
    serial_number: 'Serial number',
    location: 'Location',
    custodian: 'Custodian',
    cost_centre_id: 'Cost centre',
    project_id: 'Project',
    grant_id: 'Grant',
};

const KIND_LABELS = {
    impairment: 'Impairment',
    revaluation: 'Revaluation',
    transfer: 'Moved',
};

/** "location: Juba → Wau" for each field that changed. */
function moves(before: Assignment | null, after: Assignment | null): string {
    return (Object.keys(ASSIGNMENT_LABELS) as (keyof Assignment)[])
        .filter(
            (field) => (before?.[field] ?? null) !== (after?.[field] ?? null),
        )
        .map(
            (field) =>
                `${ASSIGNMENT_LABELS[field]}: ${before?.[field] ?? '—'} → ${after?.[field] ?? '—'}`,
        )
        .join('; ');
}

/** "2026-03" → "Mar 2026". */
function monthLabel(month: string): string {
    const [year, number] = month.split('-').map(Number);

    return new Date(year, number - 1, 1).toLocaleDateString(undefined, {
        month: 'short',
        year: 'numeric',
    });
}

/**
 * One asset: its details, its depreciation month by month (run or still to
 * come), impairment, revaluation, moves and disposal.
 */
export default function ShowFixedAsset({
    asset,
    schedule,
    adjustments,
    events,
    dimensions,
    banks,
    today,
}: Props) {
    const can = useCan();
    const manage = can('finance.assets.manage');
    const money = useMoney();

    return (
        <>
            <Head title={`${asset.number} ${asset.name}`} />
            <PageHeader
                title={`${asset.number} ${asset.name}`}
                description={`${asset.category} · ${asset.method}${asset.rate ? `, ${asset.rate}% a year` : ''} · ${asset.lifeMonths} months`}
                badges={
                    asset.disposedOn ? (
                        <StatusBadge>Disposed {asset.disposedOn}</StatusBadge>
                    ) : (
                        <StatusBadge tone="success">Held</StatusBadge>
                    )
                }
            />

            <div className="grid gap-3 lg:grid-cols-3">
                <Panel className="lg:col-span-2">
                    <PanelHeader
                        title="Depreciation"
                        description="Months already run, and what is still to come."
                    />
                    <div className="max-h-[32rem] overflow-y-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Month</TableHead>
                                    <TableHead className="text-right">
                                        Depreciation
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Value at the end
                                    </TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {schedule.map((row) => (
                                    <TableRow
                                        key={row.month}
                                        className={
                                            row.posted
                                                ? undefined
                                                : 'text-muted-foreground'
                                        }
                                    >
                                        <TableCell className="tabular-nums">
                                            {monthLabel(row.month)}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={row.amountMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={row.valueMinor} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {row.posted && (
                                                <StatusBadge tone="success">
                                                    Run
                                                </StatusBadge>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </Panel>

                <div className="grid content-start gap-3">
                    <Panel>
                        <PanelHeader title="Summary" />
                        <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-2 p-4 text-sm">
                            <dt className="text-muted-foreground">Acquired</dt>
                            <dd className="tabular-nums">{asset.acquiredOn}</dd>
                            <dt className="text-muted-foreground">Cost</dt>
                            <dd>
                                <Amount minor={asset.costMinor} />
                            </dd>
                            {asset.residualMinor > 0 && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Residual value
                                    </dt>
                                    <dd>
                                        <Amount minor={asset.residualMinor} />
                                    </dd>
                                </>
                            )}
                            {asset.openingDepreciationMinor > 0 && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Brought in depreciated
                                    </dt>
                                    <dd>
                                        <Amount
                                            minor={
                                                asset.openingDepreciationMinor
                                            }
                                        />
                                    </dd>
                                </>
                            )}
                            <dt className="text-muted-foreground">
                                Depreciation
                            </dt>
                            <dd>
                                <Amount minor={asset.accumulatedMinor} />
                            </dd>
                            {asset.revaluedMinor !== 0 && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Revalued by
                                    </dt>
                                    <dd>
                                        <Amount minor={asset.revaluedMinor} />
                                    </dd>
                                </>
                            )}
                            {asset.impairedMinor !== 0 && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Impaired by
                                    </dt>
                                    <dd>
                                        <Amount minor={asset.impairedMinor} />
                                    </dd>
                                </>
                            )}
                            {asset.surplusMinor !== 0 && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Revaluation surplus
                                    </dt>
                                    <dd>
                                        <Amount minor={asset.surplusMinor} />
                                    </dd>
                                </>
                            )}
                            <dt className="text-muted-foreground">Value</dt>
                            <dd className="font-semibold">
                                <Amount minor={asset.valueMinor} />
                            </dd>
                            <dt className="text-muted-foreground">Bought by</dt>
                            <dd>
                                {asset.bill ? (
                                    <Link
                                        href={showBill(asset.bill.id)}
                                        className="text-primary hover:underline"
                                    >
                                        Bill {asset.bill.number}
                                    </Link>
                                ) : asset.acquisition ? (
                                    <Link
                                        href={showJournal(asset.acquisition.id)}
                                        className="text-primary hover:underline"
                                    >
                                        Journal {asset.acquisition.number}
                                    </Link>
                                ) : (
                                    'Already in the books'
                                )}
                            </dd>
                            {(
                                [
                                    'tag',
                                    'serial_number',
                                    'location',
                                    'custodian',
                                ] as const
                            )
                                .filter((field) => asset.assignment[field])
                                .map((field) => (
                                    <Fragment key={field}>
                                        <dt className="text-muted-foreground">
                                            {ASSIGNMENT_LABELS[field]}
                                        </dt>
                                        <dd>{asset.assignment[field]}</dd>
                                    </Fragment>
                                ))}
                            {Object.values(asset.assignment.labels).length >
                                0 && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Charged to
                                    </dt>
                                    <dd className="text-xs">
                                        {Object.values(
                                            asset.assignment.labels,
                                        ).join(' · ')}
                                    </dd>
                                </>
                            )}
                            <dt className="text-muted-foreground">Accounts</dt>
                            <dd className="text-xs">
                                {asset.accounts.asset}
                                <br />
                                {asset.accounts.accumulated}
                                <br />
                                {asset.accounts.expense}
                            </dd>
                            {asset.disposedOn && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Proceeds
                                    </dt>
                                    <dd>
                                        <Amount
                                            minor={
                                                asset.disposalProceedsMinor ?? 0
                                            }
                                        />
                                        {asset.disposalJournalId && (
                                            <>
                                                {' · '}
                                                <Link
                                                    href={showJournal(
                                                        asset.disposalJournalId,
                                                    )}
                                                    className="text-primary hover:underline"
                                                >
                                                    journal
                                                </Link>
                                            </>
                                        )}
                                    </dd>
                                </>
                            )}
                        </dl>
                    </Panel>

                    {manage && !asset.disposedOn && (
                        <Panel>
                            <PanelHeader
                                title="Impair or revalue"
                                description="At a date in the latest depreciated month. Later months depreciate the new value over the life left."
                            />
                            <PanelBody>
                                <Form
                                    {...revalue.form(asset.id)}
                                    resetOnSuccess
                                    className="grid gap-3"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <Field
                                                id="kind"
                                                label="What"
                                                error={errors.kind}
                                                hint="Impairment: what it can still recover. Revaluation: its fair value; gains go to the revaluation surplus."
                                            >
                                                <Select
                                                    id="kind"
                                                    name="kind"
                                                    defaultValue="impairment"
                                                >
                                                    <option value="impairment">
                                                        Impairment
                                                    </option>
                                                    <option value="revaluation">
                                                        Revaluation
                                                    </option>
                                                </Select>
                                            </Field>
                                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                <Field
                                                    id="adjusted_on"
                                                    label="Date"
                                                    error={errors.adjusted_on}
                                                >
                                                    <Input
                                                        id="adjusted_on"
                                                        name="adjusted_on"
                                                        type="date"
                                                        defaultValue={today}
                                                        required
                                                    />
                                                </Field>
                                                <Field
                                                    id="value"
                                                    label="New value"
                                                    error={errors.value}
                                                >
                                                    <Input
                                                        id="value"
                                                        name="value"
                                                        inputMode="decimal"
                                                        className="text-right tabular-nums"
                                                        required
                                                    />
                                                </Field>
                                            </div>
                                            <Field
                                                id="valuation_reason"
                                                label="Reason"
                                                error={errors.reason}
                                            >
                                                <Input
                                                    id="valuation_reason"
                                                    name="reason"
                                                    placeholder="Valuer's report, damage, ..."
                                                    required
                                                />
                                            </Field>
                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                Post the new value
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </PanelBody>
                        </Panel>
                    )}

                    {manage && !asset.disposedOn && (
                        <Panel>
                            <PanelHeader
                                title="Move or assign"
                                description="Where it is, who holds it, and what its depreciation is charged to from the next run."
                            />
                            <PanelBody>
                                <Form
                                    {...transfer.form(asset.id)}
                                    className="grid gap-3"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                {(
                                                    [
                                                        'tag',
                                                        'serial_number',
                                                        'location',
                                                        'custodian',
                                                    ] as const
                                                ).map((field) => (
                                                    <Field
                                                        key={field}
                                                        id={field}
                                                        label={
                                                            ASSIGNMENT_LABELS[
                                                                field
                                                            ]
                                                        }
                                                        error={errors[field]}
                                                    >
                                                        <Input
                                                            id={field}
                                                            name={field}
                                                            defaultValue={
                                                                asset
                                                                    .assignment[
                                                                    field
                                                                ] ?? ''
                                                            }
                                                        />
                                                    </Field>
                                                ))}
                                                <Field
                                                    id="transferred_on"
                                                    label="Date"
                                                    error={
                                                        errors.transferred_on
                                                    }
                                                >
                                                    <Input
                                                        id="transferred_on"
                                                        name="transferred_on"
                                                        type="date"
                                                        defaultValue={today}
                                                        required
                                                    />
                                                </Field>
                                            </div>
                                            {dimensions.map((dimension) => {
                                                const name =
                                                    `${dimension.kind}_id` as keyof Assignment;

                                                return (
                                                    <Field
                                                        key={dimension.kind}
                                                        id={name}
                                                        label={dimension.label}
                                                        error={errors[name]}
                                                    >
                                                        <Select
                                                            id={name}
                                                            name={name}
                                                            defaultValue={
                                                                asset
                                                                    .assignment[
                                                                    name
                                                                ] ?? ''
                                                            }
                                                        >
                                                            <option value="">
                                                                None
                                                            </option>
                                                            {dimension.options.map(
                                                                (option) => (
                                                                    <option
                                                                        key={
                                                                            option.id
                                                                        }
                                                                        value={
                                                                            option.id
                                                                        }
                                                                    >
                                                                        {
                                                                            option.label
                                                                        }
                                                                    </option>
                                                                ),
                                                            )}
                                                        </Select>
                                                    </Field>
                                                );
                                            })}
                                            <Field
                                                id="transfer_reason"
                                                label="Reason"
                                                error={errors.reason}
                                            >
                                                <Input
                                                    id="transfer_reason"
                                                    name="reason"
                                                    required
                                                />
                                            </Field>
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                Save
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </PanelBody>
                        </Panel>
                    )}

                    {manage && !asset.disposedOn && (
                        <Panel>
                            <PanelHeader
                                title="Dispose of it"
                                description="Sold or written off: its cost and depreciation leave the books, with the gain or loss."
                            />
                            <PanelBody>
                                <Form
                                    {...dispose.form(asset.id)}
                                    className="grid gap-3"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                <Field
                                                    id="disposed_on"
                                                    label="Date"
                                                    error={errors.disposed_on}
                                                >
                                                    <Input
                                                        id="disposed_on"
                                                        name="disposed_on"
                                                        type="date"
                                                        defaultValue={today}
                                                        required
                                                    />
                                                </Field>
                                                <Field
                                                    id="proceeds"
                                                    label="Proceeds"
                                                    error={errors.proceeds}
                                                >
                                                    <Input
                                                        id="proceeds"
                                                        name="proceeds"
                                                        inputMode="decimal"
                                                        className="text-right tabular-nums"
                                                        placeholder="0"
                                                    />
                                                </Field>
                                            </div>
                                            <Field
                                                id="account_id"
                                                label="Received into"
                                                error={errors.account_id}
                                                hint="Leave blank when written off for nothing."
                                            >
                                                <Select
                                                    id="account_id"
                                                    name="account_id"
                                                    defaultValue=""
                                                >
                                                    <option value="">
                                                        Nothing received
                                                    </option>
                                                    {banks.map((bank) => (
                                                        <option
                                                            key={bank.id}
                                                            value={bank.id}
                                                        >
                                                            {bank.label}
                                                        </option>
                                                    ))}
                                                </Select>
                                            </Field>
                                            <Button
                                                type="submit"
                                                variant="destructive"
                                                disabled={processing}
                                            >
                                                Dispose of {asset.number}
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </PanelBody>
                        </Panel>
                    )}
                </div>
            </div>

            <AssetLog
                assetId={asset.id}
                events={events}
                today={today}
                canManage={manage && !asset.disposedOn}
            />

            {adjustments.length > 0 && (
                <Panel className="mt-3">
                    <PanelHeader title="History" />
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Date</TableHead>
                                    <TableHead>What</TableHead>
                                    <TableHead className="text-right">
                                        Change
                                    </TableHead>
                                    <TableHead className="text-right">
                                        New value
                                    </TableHead>
                                    <TableHead>Details</TableHead>
                                    <TableHead>Journal</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {adjustments.map((adjustment) => (
                                    <TableRow key={adjustment.id}>
                                        <TableCell className="tabular-nums">
                                            {adjustment.adjustedOn}
                                        </TableCell>
                                        <TableCell>
                                            {KIND_LABELS[adjustment.kind]}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={adjustment.changeMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {adjustment.valueAfterMinor !==
                                                null && (
                                                <Amount
                                                    minor={
                                                        adjustment.valueAfterMinor
                                                    }
                                                />
                                            )}
                                        </TableCell>
                                        <TableCell className="text-xs">
                                            {adjustment.kind === 'transfer'
                                                ? moves(
                                                      adjustment.before,
                                                      adjustment.after,
                                                  )
                                                : [
                                                      adjustment.surplusMinor !==
                                                          0 &&
                                                          `Surplus ${adjustment.surplusMinor > 0 ? '+' : '−'}${money(Math.abs(adjustment.surplusMinor))}`,
                                                      adjustment.lossMinor !==
                                                          0 &&
                                                          (adjustment.lossMinor >
                                                          0
                                                              ? `Loss ${money(adjustment.lossMinor)}`
                                                              : `Loss reversed ${money(-adjustment.lossMinor)}`),
                                                  ]
                                                      .filter(Boolean)
                                                      .join(' · ')}
                                            <div className="text-muted-foreground">
                                                {adjustment.reason}
                                            </div>
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {adjustment.journal && (
                                                <Link
                                                    href={showJournal(
                                                        adjustment.journal.id,
                                                    )}
                                                    className="text-primary hover:underline"
                                                >
                                                    {adjustment.journal.number}
                                                </Link>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </Panel>
            )}
        </>
    );
}
