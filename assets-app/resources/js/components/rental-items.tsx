import { Link, router, usePage } from '@inertiajs/react';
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
import { Toggle } from '@/components/work';
import { create as entryCreate, show as entryShow } from '@/routes/entries';
import { show as exceptionShow } from '@/routes/exceptions';
import { show as maintenanceShow } from '@/routes/maintenance';
import * as items from '@/routes/rentals/items';
import { show as resourceShow } from '@/routes/resources';

export type RentalItemRow = {
    id: string;
    resourceId: string;
    label: string;
    location: string | null;
    condition: string | null;
    operationalStatus: string;
    measure: 'odometer' | 'hour_meter' | null;
    handedOverAt: string | null;
    handedOverBy: string | null;
    openingReading: string | null;
    handoverCondition: string | null;
    handoverNote: string | null;
    returnedAt: string | null;
    returnedBy: string | null;
    returnedById: string | null;
    closingReading: string | null;
    returnCondition: string | null;
    returnNote: string | null;
    usage: number | null;
    verifiedAt: string | null;
    verifiedBy: string | null;
    verificationNote: string | null;
    overdue: boolean;
};

/** ADR-0037 A12: an entry started from a rental item. */
export type ContextEntry = {
    id: string;
    reference: string | null;
    sheet: string;
    status: string;
    occurredAt: string;
    by: string;
};

export type RentalIssue = {
    id: string;
    reference: string;
    title: string;
    status: string;
    open: boolean;
    severity: string;
};

type Can = {
    handover: boolean;
    return: boolean;
    report: boolean;
    verify: boolean;
};

type Options = {
    conditions: Record<string, string>;
    severities: Record<string, string>;
    restrictions: Record<string, string>;
};

const toOptions = (labels: Record<string, string>) =>
    Object.entries(labels).map(([value, label]) => ({ value, label }));

const UNIT: Record<string, string> = {
    odometer: 'Odometer',
    hour_meter: 'Hour meter',
};

function useErrors() {
    return usePage().props.errors as Record<string, string>;
}

function HandoverForm({
    rental,
    item,
    options,
    onDone,
}: {
    rental: string;
    item: RentalItemRow;
    options: Options;
    onDone: () => void;
}) {
    const errors = useErrors();
    const [data, setData] = useState({
        handed_over_at: '',
        reading_measure: '',
        opening_reading: '',
        condition: item.condition ?? '',
        note: '',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    items.handover({ rental, item: item.id }).url,
                    {
                        ...data,
                        handed_over_at: data.handed_over_at || null,
                        reading_measure: data.reading_measure || null,
                        opening_reading: data.opening_reading || null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <p className="text-sm font-medium sm:col-span-2">{item.label}</p>
            <TextField
                label="Handed over (empty: now)"
                type="datetime-local"
                value={data.handed_over_at}
                onChange={(handed_over_at) => set({ handed_over_at })}
                error={errors.handed_over_at}
            />
            <SelectField
                label="Condition"
                value={data.condition}
                onChange={(condition) => set({ condition })}
                options={toOptions(options.conditions)}
                empty="Choose…"
                error={errors.condition}
            />
            <SelectField
                label="Meter"
                value={data.reading_measure}
                onChange={(reading_measure) => set({ reading_measure })}
                options={toOptions(UNIT)}
                empty="No meter"
                error={errors.reading_measure}
            />
            {data.reading_measure !== '' && (
                <TextField
                    label="Opening reading"
                    inputMode="decimal"
                    value={data.opening_reading}
                    onChange={(opening_reading) => set({ opening_reading })}
                    error={errors.opening_reading}
                />
            )}
            <TextArea
                label="Note (optional)"
                value={data.note}
                onChange={(note) => set({ note })}
                className="sm:col-span-2"
            />
            {(errors.item || errors.agreement) && (
                <p className="text-sm text-destructive sm:col-span-2">
                    {errors.item ?? errors.agreement}
                </p>
            )}
            <p className="text-xs text-muted-foreground sm:col-span-2">
                Add handover photos under Contract and documents. Our own
                custodian stays accountable while it is out.
            </p>
            <div className="sm:col-span-2">
                <Button type="submit">Record handover</Button>
            </div>
        </form>
    );
}

function ReturnForm({
    rental,
    item,
    options,
    onDone,
}: {
    rental: string;
    item: RentalItemRow;
    options: Options;
    onDone: () => void;
}) {
    const errors = useErrors();
    const [data, setData] = useState({
        returned_at: '',
        closing_reading: '',
        condition: '',
        note: '',
    });
    const [damaged, setDamaged] = useState(false);
    const [damage, setDamage] = useState({
        title: '',
        description: '',
        severity: 'medium',
        restriction: 'none',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    items.returnMethod({ rental, item: item.id }).url,
                    {
                        ...data,
                        returned_at: data.returned_at || null,
                        closing_reading: data.closing_reading || null,
                        damage: damaged ? damage : null,
                    },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <p className="text-sm font-medium sm:col-span-2">
                {item.label}
                <span className="block text-xs font-normal text-muted-foreground">
                    Out since {item.handedOverAt}
                    {item.handoverCondition &&
                        `, ${options.conditions[item.handoverCondition]}`}
                    {item.openingReading &&
                        item.measure &&
                        ` · ${UNIT[item.measure]} ${item.openingReading}`}
                </span>
            </p>
            <TextField
                label="Returned (empty: now)"
                type="datetime-local"
                value={data.returned_at}
                onChange={(returned_at) => set({ returned_at })}
                error={errors.returned_at}
            />
            <SelectField
                label="Condition"
                value={data.condition}
                onChange={(condition) => set({ condition })}
                options={toOptions(options.conditions)}
                empty="Choose…"
                error={errors.condition}
            />
            {item.measure && (
                <TextField
                    label={`Closing ${UNIT[item.measure].toLowerCase()} reading`}
                    inputMode="decimal"
                    value={data.closing_reading}
                    onChange={(closing_reading) => set({ closing_reading })}
                    error={errors.closing_reading}
                />
            )}
            <TextArea
                label="Note (optional)"
                value={data.note}
                onChange={(note) => set({ note })}
                className="sm:col-span-2"
            />
            <div className="sm:col-span-2">
                <Check
                    label="It came back damaged or with a problem"
                    checked={damaged}
                    onChange={setDamaged}
                />
            </div>
            {damaged && (
                <>
                    <TextField
                        label="What is wrong"
                        value={damage.title}
                        onChange={(title) =>
                            setDamage((d) => ({ ...d, title }))
                        }
                        className="sm:col-span-2"
                    />
                    <SelectField
                        label="Severity"
                        value={damage.severity}
                        onChange={(severity) =>
                            setDamage((d) => ({ ...d, severity }))
                        }
                        options={toOptions(options.severities)}
                    />
                    <SelectField
                        label="Use until fixed"
                        value={damage.restriction}
                        onChange={(restriction) =>
                            setDamage((d) => ({ ...d, restriction }))
                        }
                        options={toOptions(options.restrictions)}
                    />
                    <TextArea
                        label="Details"
                        value={damage.description}
                        onChange={(description) =>
                            setDamage((d) => ({ ...d, description }))
                        }
                        className="sm:col-span-2"
                    />
                </>
            )}
            {(errors.item || errors.agreement) && (
                <p className="text-sm text-destructive sm:col-span-2">
                    {errors.item ?? errors.agreement}
                </p>
            )}
            <div className="sm:col-span-2">
                <Button type="submit">Record return</Button>
            </div>
        </form>
    );
}

function IssueForm({
    rental,
    item,
    options,
    onDone,
}: {
    rental: string;
    item: RentalItemRow;
    options: Options;
    onDone: () => void;
}) {
    const errors = useErrors();
    const [data, setData] = useState({
        title: '',
        description: '',
        severity: 'medium',
        restriction: 'none',
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(items.issues({ rental, item: item.id }).url, data, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
        >
            <TextField
                label={`What is wrong with ${item.label}`}
                value={data.title}
                onChange={(title) => set({ title })}
                error={errors.title}
                className="sm:col-span-2"
            />
            <SelectField
                label="Severity"
                value={data.severity}
                onChange={(severity) => set({ severity })}
                options={toOptions(options.severities)}
            />
            <SelectField
                label="Use until fixed"
                value={data.restriction}
                onChange={(restriction) => set({ restriction })}
                options={toOptions(options.restrictions)}
            />
            <TextArea
                label="Details"
                value={data.description}
                onChange={(description) => set({ description })}
                className="sm:col-span-2"
            />
            <div className="sm:col-span-2">
                <Button type="submit">Report</Button>
            </div>
        </form>
    );
}

function VerifyForm({
    rental,
    item,
    self,
    onDone,
}: {
    rental: string;
    item: RentalItemRow;
    self: boolean;
    onDone: () => void;
}) {
    const errors = useErrors();
    const [note, setNote] = useState('');
    const [override, setOverride] = useState(false);

    return (
        <form
            className="grid gap-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.post(
                    items.verify({ rental, item: item.id }).url,
                    { verification_note: note || null, override },
                    { preserveScroll: true, onSuccess: onDone },
                );
            }}
        >
            <p className="text-sm">
                {item.label}: returned {item.returnedAt} by {item.returnedBy}
                {item.returnCondition && `, ${item.returnCondition}`}.
            </p>
            {self && (
                <div className="grid gap-2 rounded border border-amber-300 bg-amber-50 p-3 text-sm">
                    <p>
                        You recorded this return. Someone else should verify it.
                    </p>
                    <Check
                        label="Verify it myself anyway (say why below)"
                        checked={override}
                        onChange={setOverride}
                    />
                </div>
            )}
            <TextArea
                label={self ? 'Why you verify it yourself' : 'Note (optional)'}
                value={note}
                onChange={setNote}
                error={errors.verification_note}
            />
            <div>
                <Button type="submit">Verify return</Button>
            </div>
        </form>
    );
}

/** Each asset of the agreement: handover, return, verification. */
export function RentalItemsPanel({
    rental,
    rows,
    can,
    me,
    options,
    entries = {},
    canRecord = false,
}: {
    rental: string;
    rows: RentalItemRow[];
    can: Can;
    me: string | null;
    options: Options;
    entries?: Record<string, ContextEntry[]>;
    canRecord?: boolean;
}) {
    return (
        <Panel>
            <PanelHeader title={`Assets (${rows.length})`} />
            {rows.length === 0 ? (
                <PanelBody>
                    <p className="text-sm text-muted-foreground">
                        No assets yet. Change the agreement to add them.
                    </p>
                </PanelBody>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="border-b text-left text-xs text-muted-foreground">
                            <tr>
                                <th className="px-4 py-2 font-medium">Asset</th>
                                <th className="px-4 py-2 font-medium">
                                    Handover
                                </th>
                                <th className="px-4 py-2 font-medium">
                                    Return
                                </th>
                                <th className="px-4 py-2 font-medium" />
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((i) => (
                                <tr
                                    key={i.id}
                                    className="border-b align-top last:border-0"
                                >
                                    <td className="px-4 py-2">
                                        <Link
                                            href={resourceShow(i.resourceId)}
                                            className="font-medium hover:underline"
                                        >
                                            {i.label}
                                        </Link>
                                        <div className="text-xs text-muted-foreground">
                                            {i.location ?? '—'}
                                        </div>
                                        {(entries[i.id] ?? []).length > 0 && (
                                            <div className="mt-1 text-xs">
                                                {(entries[i.id] ?? []).map(
                                                    (e, n) => (
                                                        <span key={e.id}>
                                                            {n > 0 ? ', ' : ''}
                                                            <Link
                                                                href={
                                                                    entryShow(
                                                                        e.id,
                                                                    ).url
                                                                }
                                                                className="text-primary hover:underline"
                                                            >
                                                                {e.reference ??
                                                                    e.sheet}
                                                            </Link>
                                                        </span>
                                                    ),
                                                )}
                                            </div>
                                        )}
                                    </td>
                                    <td className="px-4 py-2">
                                        {i.handedOverAt ? (
                                            <>
                                                {i.handedOverAt}
                                                <div className="text-xs text-muted-foreground">
                                                    {[
                                                        i.handedOverBy,
                                                        i.handoverCondition &&
                                                            options.conditions[
                                                                i
                                                                    .handoverCondition
                                                            ],
                                                        i.openingReading &&
                                                            i.measure &&
                                                            `${UNIT[i.measure]} ${i.openingReading}`,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </div>
                                            </>
                                        ) : (
                                            <span className="text-muted-foreground">
                                                Not yet
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-4 py-2">
                                        {i.returnedAt ? (
                                            <>
                                                {i.returnedAt}
                                                <div className="text-xs text-muted-foreground">
                                                    {[
                                                        i.returnedBy,
                                                        i.returnCondition &&
                                                            options.conditions[
                                                                i
                                                                    .returnCondition
                                                            ],
                                                        i.usage !== null &&
                                                            `used ${i.usage}`,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </div>
                                                <div className="mt-1">
                                                    {i.verifiedAt ? (
                                                        <Badge tone="success">
                                                            Verified by{' '}
                                                            {i.verifiedBy}
                                                        </Badge>
                                                    ) : (
                                                        <Badge tone="warning">
                                                            To verify
                                                        </Badge>
                                                    )}
                                                </div>
                                            </>
                                        ) : i.overdue ? (
                                            <Badge tone="danger">Overdue</Badge>
                                        ) : (
                                            <span className="text-muted-foreground">
                                                {i.handedOverAt ? 'Out' : '—'}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-4 py-2">
                                        <div className="flex flex-wrap justify-end gap-2">
                                            {can.handover &&
                                                !i.handedOverAt && (
                                                    <Toggle label="Hand over">
                                                        {(done) => (
                                                            <HandoverForm
                                                                rental={rental}
                                                                item={i}
                                                                options={
                                                                    options
                                                                }
                                                                onDone={done}
                                                            />
                                                        )}
                                                    </Toggle>
                                                )}
                                            {can.return &&
                                                i.handedOverAt &&
                                                !i.returnedAt && (
                                                    <Toggle label="Record return">
                                                        {(done) => (
                                                            <ReturnForm
                                                                rental={rental}
                                                                item={i}
                                                                options={
                                                                    options
                                                                }
                                                                onDone={done}
                                                            />
                                                        )}
                                                    </Toggle>
                                                )}
                                            {can.verify &&
                                                i.returnedAt &&
                                                !i.verifiedAt && (
                                                    <Toggle label="Verify">
                                                        {(done) => (
                                                            <VerifyForm
                                                                rental={rental}
                                                                item={i}
                                                                self={
                                                                    i.returnedById ===
                                                                    me
                                                                }
                                                                onDone={done}
                                                            />
                                                        )}
                                                    </Toggle>
                                                )}
                                            {canRecord &&
                                                i.handedOverAt &&
                                                !i.returnedAt && (
                                                    <Link
                                                        href={
                                                            entryCreate({
                                                                query: {
                                                                    context: `rental_item:${i.id}`,
                                                                },
                                                            }).url
                                                        }
                                                        className="inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium hover:bg-muted"
                                                    >
                                                        Record an entry
                                                    </Link>
                                                )}
                                            {can.report && i.handedOverAt && (
                                                <Toggle
                                                    label="Report damage"
                                                    variant="outline"
                                                >
                                                    {(done) => (
                                                        <IssueForm
                                                            rental={rental}
                                                            item={i}
                                                            options={options}
                                                            onDone={done}
                                                        />
                                                    )}
                                                </Toggle>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Panel>
    );
}

/** Issues raised under the agreement and maintenance while it was out. */
export function RentalWorkPanel({
    issues,
    maintenance,
    maintenanceBy,
}: {
    issues: RentalIssue[];
    maintenance: {
        id: string;
        reference: string;
        title: string;
        status: string;
        asset: string;
    }[];
    maintenanceBy: string;
}) {
    if (issues.length === 0 && maintenance.length === 0) {
        return null;
    }

    return (
        <Panel>
            <PanelHeader
                title="Damage, issues and maintenance"
                description={`Maintained by: ${maintenanceBy}. Closing the agreement never closes these.`}
            />
            <PanelBody className="grid gap-2 text-sm">
                {issues.map((e) => (
                    <div
                        key={e.id}
                        className="flex flex-wrap items-center gap-2"
                    >
                        <Link
                            href={exceptionShow(e.id)}
                            className="font-medium hover:underline"
                        >
                            {e.reference}
                        </Link>
                        <span>{e.title}</span>
                        <Badge tone={e.open ? 'warning' : 'neutral'}>
                            {e.open ? 'Open' : e.status}
                        </Badge>
                    </div>
                ))}
                {maintenance.map((m) => (
                    <div
                        key={m.id}
                        className="flex flex-wrap items-center gap-2"
                    >
                        <Link
                            href={maintenanceShow(m.id)}
                            className="font-medium hover:underline"
                        >
                            {m.reference}
                        </Link>
                        <span>
                            {m.title} · {m.asset}
                        </span>
                        <Badge tone="neutral">{m.status}</Badge>
                    </div>
                ))}
            </PanelBody>
        </Panel>
    );
}
