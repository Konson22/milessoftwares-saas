import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Badge,
    Check,
    SelectField,
    TextArea,
    TextField,
} from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { History, Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import type { HistoryEvent } from '@/lib/work';
import { show as exceptionShow } from '@/routes/exceptions';
import { show as resourceShow } from '@/routes/resources';
import { close, found, index } from '@/routes/verifications';
import { check } from '@/routes/verifications/items';
import type { SessionRow } from './index';

type Item = {
    id: string;
    resourceId: string;
    label: string;
    category: string | null;
    location: string | null;
    expected: boolean;
    result: string | null;
    condition: string | null;
    seenLocation: string | null;
    note: string | null;
    checkedBy: string | null;
    exceptionId: string | null;
};

type Props = {
    session: SessionRow;
    items: Item[];
    results: Record<string, string>;
    conditions: Record<string, string>;
    locations: Option[];
    canWork: boolean;
    history: HistoryEvent[];
};

const TONE: Record<string, 'success' | 'danger' | 'warning' | 'info'> = {
    found: 'success',
    missing: 'danger',
    damaged: 'warning',
    elsewhere: 'info',
};

function CheckForm({
    session,
    item,
    result,
    conditions,
    locations,
    onDone,
}: {
    session: SessionRow;
    item: Item;
    result: string;
    conditions: Record<string, string>;
    locations: Option[];
    onDone: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        condition: item.condition ?? '',
        seen_location_id: '',
        note: item.note ?? '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    check({ verification: session.id, item: item.id }).url,
                    {
                        result,
                        condition: data.condition || null,
                        seen_location_id: data.seen_location_id || null,
                        note: data.note || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <p className="text-sm font-medium">{item.label}</p>
            {result !== 'missing' && (
                <SelectField
                    label="Condition"
                    value={data.condition}
                    onChange={(condition) => set({ condition })}
                    options={Object.entries(conditions).map(
                        ([value, label]) => ({ value, label }),
                    )}
                    empty="Not assessed"
                    error={errors.condition}
                />
            )}
            {result === 'elsewhere' && (
                <SelectField
                    label="Where it was found"
                    value={data.seen_location_id}
                    onChange={(seen_location_id) => set({ seen_location_id })}
                    options={locations}
                    empty="Choose…"
                    error={errors.seen_location_id}
                />
            )}
            <TextArea
                label={
                    result === 'missing'
                        ? 'Where did you look?'
                        : result === 'damaged'
                          ? 'Describe the damage'
                          : 'Note (optional)'
                }
                value={data.note}
                onChange={(note) => set({ note })}
                error={errors.note}
            />
            <div>
                <Button type="submit">Save</Button>
            </div>
        </form>
    );
}

/** One verification count: check each asset, then close and reconcile. */
export default function VerificationShow({
    session,
    items,
    results,
    conditions,
    locations,
    canWork,
    history,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const [code, setCode] = useState('');
    const [moveFound, setMoveFound] = useState(true);
    const [notes, setNotes] = useState('');
    const left = items.filter((i) => i.result === null).length;

    return (
        <>
            <Head title={`${session.reference} · ${session.title}`} />
            <PageHeader
                title={`${session.reference} · ${session.title}`}
                description={
                    <>
                        <Link href={index()} className="hover:underline">
                            Verification counts
                        </Link>{' '}
                        ·{' '}
                        {[
                            session.location,
                            session.department,
                            session.category,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </>
                }
                badges={
                    <Badge
                        tone={session.status === 'open' ? 'info' : 'success'}
                    >
                        {session.status === 'open'
                            ? `${session.checked} of ${session.total} checked`
                            : 'Closed'}
                    </Badge>
                }
                actions={
                    canWork && (
                        <Toggle label="Close and reconcile">
                            {(done) => (
                                <div className="grid gap-4">
                                    {left > 0 ? (
                                        <p className="text-sm text-destructive">
                                            {left}{' '}
                                            {left === 1
                                                ? 'asset is'
                                                : 'assets are'}{' '}
                                            not checked yet.
                                        </p>
                                    ) : (
                                        <p className="text-sm">
                                            Each missing or damaged asset raises
                                            an issue. Conditions seen are saved
                                            on the assets.
                                        </p>
                                    )}
                                    <Check
                                        label="Move assets found elsewhere to where they were found"
                                        checked={moveFound}
                                        onChange={setMoveFound}
                                    />
                                    <TextArea
                                        label="Notes (optional)"
                                        value={notes}
                                        onChange={setNotes}
                                    />
                                    {errors.verification && (
                                        <p className="text-sm text-destructive">
                                            {errors.verification}
                                        </p>
                                    )}
                                    <div>
                                        <Button
                                            disabled={left > 0}
                                            onClick={() =>
                                                router.post(
                                                    close(session.id).url,
                                                    {
                                                        move_found: moveFound,
                                                        notes: notes || null,
                                                    },
                                                    { onSuccess: done },
                                                )
                                            }
                                        >
                                            Close count
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </Toggle>
                    )
                }
            />

            {session.summary && (
                <div className="mb-5 flex flex-wrap gap-2 text-sm">
                    {Object.entries(results).map(([key, label]) => (
                        <Badge key={key} tone={TONE[key]}>
                            {label}: {session.summary?.[key] ?? 0}
                        </Badge>
                    ))}
                    <Badge tone="neutral">
                        Not expected: {session.summary.unexpected ?? 0}
                    </Badge>
                </div>
            )}

            <div className="grid gap-6">
                {canWork && (
                    <Panel>
                        <PanelBody>
                            <form
                                className="flex flex-wrap items-end gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    router.post(
                                        found(session.id).url,
                                        { code },
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => setCode(''),
                                        },
                                    );
                                }}
                            >
                                <TextField
                                    label="Found an asset not on the list? Its code, barcode or label code"
                                    value={code}
                                    onChange={setCode}
                                    error={errors.code}
                                    className="w-full sm:w-96"
                                />
                                <Button type="submit" variant="outline">
                                    Add as found
                                </Button>
                            </form>
                        </PanelBody>
                    </Panel>
                )}

                <Panel>
                    <PanelHeader title={`Assets (${items.length})`} />
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <tbody>
                                {items.map((item) => (
                                    <tr
                                        key={item.id}
                                        className="border-b align-top last:border-0"
                                    >
                                        <td className="px-4 py-2">
                                            <Link
                                                href={resourceShow(
                                                    item.resourceId,
                                                )}
                                                className="font-medium hover:underline"
                                            >
                                                {item.label}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {[item.category, item.location]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                                {!item.expected &&
                                                    ' · not expected here'}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2">
                                            {item.result ? (
                                                <>
                                                    <Badge
                                                        tone={TONE[item.result]}
                                                    >
                                                        {results[item.result]}
                                                    </Badge>
                                                    <div className="mt-1 text-xs text-muted-foreground">
                                                        {[
                                                            item.condition &&
                                                                conditions[
                                                                    item
                                                                        .condition
                                                                ],
                                                            item.seenLocation,
                                                            item.note,
                                                            item.checkedBy,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </div>
                                                    {item.exceptionId && (
                                                        <Link
                                                            href={exceptionShow(
                                                                item.exceptionId,
                                                            )}
                                                            className="text-xs hover:underline"
                                                        >
                                                            Issue raised
                                                        </Link>
                                                    )}
                                                </>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    Not checked
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-2">
                                            {canWork && (
                                                <div className="flex flex-wrap justify-end gap-2">
                                                    <Button
                                                        size="sm"
                                                        variant={
                                                            item.result ===
                                                            'found'
                                                                ? 'default'
                                                                : 'outline'
                                                        }
                                                        onClick={() =>
                                                            router.post(
                                                                check({
                                                                    verification:
                                                                        session.id,
                                                                    item: item.id,
                                                                }).url,
                                                                {
                                                                    result: 'found',
                                                                },
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        Found
                                                    </Button>
                                                    {(
                                                        [
                                                            'damaged',
                                                            'elsewhere',
                                                            'missing',
                                                        ] as const
                                                    ).map((r) => (
                                                        <Toggle
                                                            key={r}
                                                            label={results[r]}
                                                            variant="outline"
                                                        >
                                                            {(done) => (
                                                                <CheckForm
                                                                    session={
                                                                        session
                                                                    }
                                                                    item={item}
                                                                    result={r}
                                                                    conditions={
                                                                        conditions
                                                                    }
                                                                    locations={
                                                                        locations
                                                                    }
                                                                    onDone={
                                                                        done
                                                                    }
                                                                />
                                                            )}
                                                        </Toggle>
                                                    ))}
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>

                <History events={history} />
            </div>
        </>
    );
}
