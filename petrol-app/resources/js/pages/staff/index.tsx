import { Form, Head, router, usePage } from '@inertiajs/react';
import {
    CalendarCheck,
    Fuel,
    LayoutGrid,
    List,
    MapPin,
    Pencil,
    Phone,
    Plus,
    Receipt,
    UserCheck,
    UserPlus,
    UserX,
    Users,
    Wallet,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { SearchField } from '@miles/ui/components/search-field';
import { StatCard } from '@miles/ui/components/stat-card';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { cn } from '@miles/ui/lib/utils';
import { Field, Select } from '@/components/field';
import { HandOver, SignInChoice } from '@/components/attendant-sign-in';
import { AppDialog } from '@/components/dialogs';
import { RowActions, type RowAction } from '@/components/row-actions';
import { formatMoney } from '@/lib/money';
import { index as salesIndex } from '@/routes/sales';
import { attendance, pay, store, update } from '@/routes/staff';
import {
    destroy as unassign,
    store as assign,
} from '@/routes/shifts/assignments';

type Attendant = {
    id: string;
    name: string;
    employeeCode: string;
    phone: string | null;
    userId: string | null;
    userName: string | null;
    active: boolean;
    stations: string[];
    onDuty: {
        assignmentId: string;
        shiftId: string;
        branchId: string;
        station: string;
        shift: string;
        pump: string;
    }[];
    salesToday: number;
    salesTodayMinor: number;
    litresToday: string;
};

type Station = { id: string; name: string; canManage: boolean };

/** The station being worked in: its open shift and pumps (StaffController::pumps). */
type Pumps = {
    branchId: string;
    station: string;
    shift: { id: string; number: string } | null;
    canRemove: boolean;
    sharedPumps: boolean;
    nozzles: {
        id: string;
        code: string;
        pump: string | null;
        pumpId?: string | null;
        product: string | null;
        on: { attendantId: string; name: string | null }[];
    }[];
} | null;

type Show = 'all' | 'duty' | 'active' | 'inactive';

type View = 'table' | 'cards';

const VIEW_KEY = 'petrol.staff.view';

/**
 * The company's pump attendants: where each works, who is on a pump now,
 * and what they sold today. Sign-in accounts and roles are the workspace's.
 */
export default function Staff({
    attendants,
    stations,
    users,
    canManage,
    pumps,
}: {
    attendants: Attendant[];
    stations: Station[];
    users: { id: string; name: string; email: string }[];
    canManage: boolean;
    pumps: Pumps;
}) {
    const { workspace, currency, flash, branchPermissions } = usePage().props;
    const may = (...permissions: string[]) =>
        permissions.some((permission) =>
            branchPermissions.includes(permission),
        );
    const handOver = flash.attendantSignIn;
    // A sign-in belongs to one attendant: offer only the free ones.
    const linked = new Set(attendants.map((row) => row.userId).filter(Boolean));
    const freeUsers = users.filter((user) => !linked.has(user.id));
    const money = (minor: number) => formatMoney(minor, currency ?? 'SSP');
    // Who the modal edits; the row is read fresh from the props, so a pump
    // assigned in the modal shows at once.
    const [editingId, setEditingId] = useState<string | 'new' | null>(null);
    const editing =
        editingId === 'new'
            ? 'new'
            : (attendants.find((row) => row.id === editingId) ?? null);
    const setEditing = (target: Attendant | 'new') => {
        setEditingId(target === 'new' ? 'new' : target.id);
    };
    const [search, setSearch] = useState('');
    const [station, setStation] = useState('');
    const [show, setShow] = useState<Show>('all');
    // Table or cards, as this browser last chose.
    const [view, setView] = useState<View>('table');
    useEffect(() => {
        if (window.localStorage.getItem(VIEW_KEY) === 'cards') {
            setView('cards');
        }
    }, []);
    const choose = (next: View) => {
        setView(next);
        window.localStorage.setItem(VIEW_KEY, next);
    };

    /** What can be done for one attendant here; the first is the button. */
    const actionsFor = (row: Attendant): RowAction[] => [
        ...(canManage
            ? [
                  {
                      label: 'Edit',
                      icon: Pencil,
                      onSelect: () => setEditing(row),
                  },
              ]
            : []),
        ...(may('petrol.sales.view')
            ? [
                  {
                      label: 'Sales today',
                      icon: Receipt,
                      href: salesIndex.url({
                          query: { attendant: row.id },
                      }),
                  },
              ]
            : []),
        ...(may('petrol.staff.view', 'petrol.staff.attendance')
            ? [
                  {
                      label: 'Attendance',
                      icon: CalendarCheck,
                      href: attendance.url(),
                  },
              ]
            : []),
        ...(may('petrol.staff.view', 'petrol.staff.pay', 'petrol.staff.approve')
            ? [{ label: 'Pay and advances', icon: Wallet, href: pay.url() }]
            : []),
        ...(row.phone
            ? [
                  {
                      label: `Call ${row.phone}`,
                      icon: Phone,
                      href: `tel:${row.phone.replace(/\s+/g, '')}`,
                      external: true,
                  },
              ]
            : []),
    ];
    const members = workspace
        ? new URL('members', workspace.url).toString()
        : null;
    const stationName = (id: string) =>
        stations.find((row) => row.id === id)?.name ?? 'Station';

    const query = search.trim().toLowerCase();
    const shown = attendants.filter(
        (row) =>
            (query === '' ||
                row.name.toLowerCase().includes(query) ||
                row.employeeCode.toLowerCase().includes(query) ||
                (row.phone ?? '').includes(query)) &&
            (station === '' || row.stations.includes(station)) &&
            (show === 'all' ||
                (show === 'duty' && row.onDuty.length > 0) ||
                (show === 'active' && row.active) ||
                (show === 'inactive' && !row.active)),
    );
    const active = attendants.filter((row) => row.active).length;
    const onDuty = attendants.filter((row) => row.onDuty.length > 0).length;
    const unplaced = attendants.filter(
        (row) => row.active && row.stations.length === 0,
    ).length;
    const soldToday = attendants.reduce(
        (sum, row) => sum + row.salesTodayMinor,
        0,
    );

    return (
        <>
            <Head title="Staff" />
            <PageHeader
                title="Staff"
                actions={
                    <>
                        {members && (
                            <Button variant="outline" asChild>
                                <a href={members}>
                                    <UserPlus className="size-4" aria-hidden />
                                    Invite staff
                                </a>
                            </Button>
                        )}
                        {canManage && (
                            <Button onClick={() => setEditing('new')}>
                                <Plus className="size-4" aria-hidden />
                                Add attendant
                            </Button>
                        )}
                    </>
                }
            />

            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="Pump attendants"
                    value={active}
                    hint={`${attendants.length - active} inactive`}
                    icon={Users}
                    accent="slate"
                />
                <StatCard
                    label="On a pump now"
                    value={onDuty}
                    hint="Assigned on an open shift"
                    icon={UserCheck}
                    accent="emerald"
                />
                <StatCard
                    label="Sold today"
                    value={money(soldToday)}
                    hint="Posted sales by these attendants"
                    icon={Fuel}
                    accent="blue"
                />
                <StatCard
                    label="Not placed"
                    value={unplaced}
                    hint="Active, but at no station in this view"
                    icon={Users}
                    accent={unplaced > 0 ? 'amber' : 'slate'}
                />
            </div>

            {handOver && (
                <div className="mt-4">
                    <HandOver {...handOver} />
                </div>
            )}

            <AppDialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditingId(null)}
                maxWidth="3xl"
                icon={UserPlus}
                header={
                    editing && editing !== 'new' ? (
                        <Avatar row={editing} large />
                    ) : undefined
                }
                title={
                    editing === 'new' || editing === null
                        ? 'New attendant'
                        : `Edit ${editing.name}`
                }
                description={
                    editing && editing !== 'new'
                        ? [editing.employeeCode, editing.phone]
                              .filter(Boolean)
                              .join(' · ')
                        : 'Their details, sign-in and the stations they work at.'
                }
            >
                {editing !== null && (
                    <div className="grid gap-5">
                        {editing !== 'new' && pumps && (
                            <PumpAssignment attendant={editing} pumps={pumps} />
                        )}
                        <AttendantForm
                            key={editing === 'new' ? 'new' : editing.id}
                            attendant={editing === 'new' ? null : editing}
                            stations={stations}
                            users={
                                editing === 'new'
                                    ? freeUsers
                                    : [
                                          ...users.filter(
                                              (user) =>
                                                  user.id === editing.userId,
                                          ),
                                          ...freeUsers,
                                      ]
                            }
                            onDone={() => setEditingId(null)}
                        />
                    </div>
                )}
            </AppDialog>

            <Panel className="mt-4">
                <PanelHeader
                    title="Attendants"
                    description="Who sells at the pumps. Link one to a sign-in when they record sales themselves; accounts and roles are managed under the workspace's Members."
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <SearchField
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Name, code or phone"
                                aria-label="Find an attendant"
                                className="w-52"
                            />
                            {stations.length > 1 && (
                                <Select
                                    aria-label="Station"
                                    value={station}
                                    onChange={(event) =>
                                        setStation(event.target.value)
                                    }
                                    placeholder="All stations"
                                    options={stations.map((row) => ({
                                        value: row.id,
                                        label: row.name,
                                    }))}
                                    className="w-44"
                                />
                            )}
                            <Select
                                aria-label="Show"
                                value={show}
                                onChange={(event) =>
                                    setShow(event.target.value as Show)
                                }
                                options={[
                                    { value: 'all', label: 'Everyone' },
                                    { value: 'duty', label: 'On a pump now' },
                                    { value: 'active', label: 'Active' },
                                    { value: 'inactive', label: 'Inactive' },
                                ]}
                                className="w-36"
                            />
                            <div
                                role="group"
                                aria-label="Layout"
                                className="flex rounded-md border"
                            >
                                {(
                                    [
                                        ['table', List, 'Table'],
                                        ['cards', LayoutGrid, 'Cards'],
                                    ] as const
                                ).map(([value, Icon, label]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        aria-pressed={view === value}
                                        aria-label={label}
                                        title={label}
                                        onClick={() => choose(value)}
                                        className={cn(
                                            'flex h-9 w-9 items-center justify-center first:rounded-l-md last:rounded-r-md',
                                            view === value
                                                ? 'bg-primary text-primary-foreground'
                                                : 'text-muted-foreground hover:bg-slate-100',
                                        )}
                                    >
                                        <Icon className="size-4" aria-hidden />
                                    </button>
                                ))}
                            </div>
                        </div>
                    }
                />
                {shown.length === 0 ? (
                    <PanelBody>
                        <EmptyState
                            icon={Users}
                            title={
                                attendants.length === 0
                                    ? 'No attendants yet'
                                    : 'Nobody matches'
                            }
                            action={
                                canManage &&
                                attendants.length === 0 && (
                                    <Button onClick={() => setEditing('new')}>
                                        Add the first attendant
                                    </Button>
                                )
                            }
                        />
                    </PanelBody>
                ) : view === 'cards' ? (
                    <div className="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-3">
                        {shown.map((row) => (
                            <article
                                key={row.id}
                                className={cn(
                                    'group flex flex-col overflow-hidden rounded-xl border bg-card shadow-sm transition-shadow hover:border-slate-300 hover:shadow-md',
                                    !row.active && 'bg-slate-50',
                                )}
                            >
                                <div
                                    aria-hidden
                                    className={cn(
                                        'h-1',
                                        statusOf(row) === 'duty'
                                            ? 'bg-emerald-500'
                                            : statusOf(row) === 'off'
                                              ? 'bg-blue-500'
                                              : 'bg-slate-300',
                                    )}
                                />
                                <div className="flex items-start gap-3 px-4 pt-4">
                                    <Avatar row={row} large />
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-base font-semibold">
                                            {row.name}
                                        </p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {row.employeeCode}
                                            {row.phone ? ` · ${row.phone}` : ''}
                                        </p>
                                        <div className="mt-2">
                                            <DutyBadge row={row} />
                                        </div>
                                    </div>
                                </div>
                                <div className="grid grid-cols-2 gap-2 px-4 pt-4">
                                    <div className="rounded-lg bg-slate-50 px-3 py-2">
                                        <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                            Sold today
                                        </p>
                                        <p className="mt-0.5 font-semibold tabular-nums">
                                            {row.salesToday > 0
                                                ? money(row.salesTodayMinor)
                                                : '—'}
                                        </p>
                                    </div>
                                    <div className="rounded-lg bg-slate-50 px-3 py-2">
                                        <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                            Litres
                                        </p>
                                        <p className="mt-0.5 font-semibold tabular-nums">
                                            {row.salesToday > 0
                                                ? `${row.litresToday} L`
                                                : '—'}
                                        </p>
                                    </div>
                                </div>
                                <div className="flex flex-1 flex-col gap-2.5 px-4 py-4">
                                    <Stations row={row} name={stationName} />
                                    <SignIn row={row} />
                                </div>
                                <div className="border-t bg-slate-50 px-3 py-2.5">
                                    <RowActions
                                        actions={actionsFor(row)}
                                        inline={2}
                                        label={row.name}
                                        stretch
                                    />
                                </div>
                            </article>
                        ))}
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b bg-slate-50 text-xs text-slate-600 uppercase">
                                <tr>
                                    <th className="px-4 py-2.5 font-semibold tracking-wide">
                                        Attendant
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold tracking-wide">
                                        Stations
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold tracking-wide">
                                        Status
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold tracking-wide">
                                        Today
                                    </th>
                                    <th className="px-4 py-2.5 font-semibold tracking-wide">
                                        Sign-in
                                    </th>
                                    <th className="px-4 py-2.5 text-right font-semibold tracking-wide">
                                        <span className="sr-only">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {shown.map((row) => (
                                    <tr
                                        key={row.id}
                                        className={cn(
                                            'align-middle hover:bg-slate-50',
                                            !row.active &&
                                                'bg-slate-50 text-muted-foreground',
                                        )}
                                    >
                                        <td className="px-4 py-3">
                                            <div className="flex items-center gap-3">
                                                <Avatar row={row} />
                                                <div className="min-w-0">
                                                    <p className="font-medium text-foreground">
                                                        {row.name}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {row.employeeCode}
                                                        {row.phone
                                                            ? ` · ${row.phone}`
                                                            : ''}
                                                    </p>
                                                </div>
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <Stations
                                                row={row}
                                                name={stationName}
                                            />
                                        </td>
                                        <td className="px-4 py-3">
                                            <DutyBadge row={row} detail />
                                        </td>
                                        <td className="px-4 py-3 text-right tabular-nums">
                                            {row.salesToday > 0 ? (
                                                <>
                                                    <p className="font-medium text-foreground">
                                                        {money(
                                                            row.salesTodayMinor,
                                                        )}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {row.litresToday} L ·{' '}
                                                        {row.salesToday} sales
                                                    </p>
                                                </>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    —
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <SignIn row={row} />
                                        </td>
                                        <td className="px-4 py-3">
                                            <RowActions
                                                actions={actionsFor(row)}
                                                label={row.name}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>
        </>
    );
}

/** Add an attendant, or change one: details, sign-in, and the stations they work at. */
function AttendantForm({
    attendant,
    stations,
    users,
    onDone,
}: {
    attendant: Attendant | null;
    stations: Station[];
    users: { id: string; name: string; email: string }[];
    onDone: () => void;
}) {
    const action = attendant ? update.form(attendant.id) : store.form();
    const managed = stations.filter((row) => row.canManage);
    const elsewhere = attendant
        ? attendant.stations.filter(
              (id) => !managed.some((row) => row.id === id),
          )
        : [];

    return (
        <section className="grid gap-3">
            <h3 className="text-sm font-semibold text-slate-700">Details</h3>
            <div>
                <Form
                    {...action}
                    options={{ preserveScroll: true }}
                    onSuccess={onDone}
                    className="grid gap-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-3 md:grid-cols-2">
                                <Field
                                    id="name"
                                    label="Name"
                                    error={errors.name}
                                >
                                    <Input
                                        id="name"
                                        name="name"
                                        defaultValue={attendant?.name}
                                        required
                                        autoFocus
                                    />
                                </Field>
                                <Field
                                    id="employee_code"
                                    label="Employee code"
                                    error={errors.employee_code}
                                >
                                    <Input
                                        id="employee_code"
                                        name="employee_code"
                                        defaultValue={attendant?.employeeCode}
                                        required
                                    />
                                </Field>
                                <Field
                                    id="phone"
                                    label="Phone"
                                    error={errors.phone}
                                >
                                    <Input
                                        id="phone"
                                        name="phone"
                                        type="tel"
                                        defaultValue={attendant?.phone ?? ''}
                                    />
                                </Field>
                                {attendant?.userId && (
                                    <Field
                                        id="user_id"
                                        label="Sign-in"
                                        hint="Choose None to unlink it. The account itself stays in the workspace's members."
                                        error={errors.user_id}
                                    >
                                        <Select
                                            id="user_id"
                                            name="user_id"
                                            defaultValue={attendant.userId}
                                            placeholder="None"
                                            options={users.map((user) => ({
                                                value: user.id,
                                                label: `${user.name} (${user.email})`,
                                            }))}
                                        />
                                    </Field>
                                )}
                            </div>

                            {!attendant?.userId && (
                                <SignInChoice
                                    idPrefix={attendant ? attendant.id : 'new'}
                                    users={users}
                                    errors={errors}
                                    allowLink
                                />
                            )}

                            <fieldset>
                                <legend className="mb-2 text-sm font-medium">
                                    Works at
                                </legend>
                                <div className="flex flex-wrap gap-2">
                                    {managed.map((row) => (
                                        <label
                                            key={row.id}
                                            className="flex items-center gap-2 border px-2.5 py-1.5 text-sm has-[:checked]:border-primary has-[:checked]:bg-blue-50"
                                        >
                                            <input
                                                type="checkbox"
                                                name="stations[]"
                                                value={row.id}
                                                defaultChecked={
                                                    attendant
                                                        ? attendant.stations.includes(
                                                              row.id,
                                                          )
                                                        : managed.length === 1
                                                }
                                            />
                                            {row.name}
                                        </label>
                                    ))}
                                </div>
                                {elsewhere.length > 0 && (
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        Also at{' '}
                                        {elsewhere
                                            .map(
                                                (id) =>
                                                    stations.find(
                                                        (row) => row.id === id,
                                                    )?.name ??
                                                    'another station',
                                            )
                                            .join(', ')}
                                        , which you do not manage.
                                    </p>
                                )}
                                {errors.stations && (
                                    <p className="mt-1 text-sm text-destructive">
                                        {errors.stations}
                                    </p>
                                )}
                            </fieldset>

                            <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-3">
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="hidden"
                                        name="active"
                                        value="0"
                                    />
                                    <input
                                        type="checkbox"
                                        name="active"
                                        value="1"
                                        defaultChecked={
                                            attendant?.active ?? true
                                        }
                                    />
                                    Active: can be put on a pump
                                </label>
                                <div className="flex gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={onDone}
                                    >
                                        Cancel
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {attendant
                                            ? 'Save attendant'
                                            : 'Add attendant'}
                                    </Button>
                                </div>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </section>
    );
}

function initialsOf(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');
}

type Status = 'duty' | 'off' | 'inactive';

function statusOf(row: Attendant): Status {
    if (!row.active) {
        return 'inactive';
    }
    return row.onDuty.length > 0 ? 'duty' : 'off';
}

const PILL_TONES = {
    success: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
    info: 'bg-blue-50 text-blue-700 ring-blue-200',
    warning: 'bg-amber-50 text-amber-800 ring-amber-200',
    neutral: 'bg-slate-100 text-slate-600 ring-slate-200',
} as const;

const DOT_TONES = {
    success: 'bg-emerald-500',
    info: 'bg-blue-500',
    warning: 'bg-amber-500',
    neutral: 'bg-slate-400',
} as const;

/** A rounded label with a status dot or an icon. */
function Pill({
    tone,
    icon: Icon,
    children,
}: {
    tone: keyof typeof PILL_TONES;
    icon?: typeof MapPin;
    children: React.ReactNode;
}) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                PILL_TONES[tone],
            )}
        >
            {Icon ? (
                <Icon className="size-3" aria-hidden />
            ) : (
                <span
                    aria-hidden
                    className={cn('size-1.5 rounded-full', DOT_TONES[tone])}
                />
            )}
            {children}
        </span>
    );
}

function Avatar({ row, large }: { row: Attendant; large?: boolean }) {
    const status = statusOf(row);
    return (
        <span aria-hidden className="relative shrink-0">
            <span
                className={cn(
                    'flex items-center justify-center rounded-full font-semibold',
                    large ? 'size-11 text-sm' : 'size-9 text-xs',
                    status === 'inactive'
                        ? 'bg-slate-200 text-slate-500'
                        : status === 'duty'
                          ? 'bg-emerald-100 text-emerald-800'
                          : 'bg-blue-100 text-blue-800',
                )}
            >
                {initialsOf(row.name)}
            </span>
            <span
                className={cn(
                    'absolute right-0 bottom-0 size-2.5 rounded-full ring-2 ring-white',
                    status === 'duty'
                        ? 'bg-emerald-500'
                        : status === 'off'
                          ? 'bg-blue-500'
                          : 'bg-slate-400',
                )}
            />
        </span>
    );
}

/** Inactive, on a pump (which one, with `detail`), or off duty. */
function DutyBadge({ row, detail }: { row: Attendant; detail?: boolean }) {
    if (!row.active) {
        return <Pill tone="neutral">Inactive</Pill>;
    }
    if (row.onDuty.length === 0) {
        return <Pill tone="info">Off duty</Pill>;
    }
    if (!detail) {
        return <Pill tone="success">On {row.onDuty[0].pump}</Pill>;
    }
    return (
        <div className="grid gap-1">
            {row.onDuty.map((duty) => (
                <div
                    key={`${duty.shift}-${duty.pump}`}
                    className="flex flex-wrap items-center gap-1.5 text-xs"
                >
                    <Pill tone="success">On {duty.pump}</Pill>
                    <span className="text-muted-foreground">
                        {duty.station} · shift {duty.shift}
                    </span>
                </div>
            ))}
        </div>
    );
}

function Stations({
    row,
    name,
}: {
    row: Attendant;
    name: (id: string) => string;
}) {
    if (row.stations.length === 0) {
        return (
            <div>
                <Pill tone="warning">Not placed</Pill>
            </div>
        );
    }
    return (
        <div className="flex flex-wrap gap-1">
            {row.stations.map((id) => (
                <span
                    key={id}
                    className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2 py-0.5 text-xs font-medium text-slate-700"
                >
                    <MapPin className="size-3 text-slate-400" aria-hidden />
                    {name(id)}
                </span>
            ))}
        </div>
    );
}

function SignIn({ row }: { row: Attendant }) {
    return row.userName ? (
        <span className="inline-flex items-center gap-1.5 text-xs text-slate-700">
            <span className="flex size-5 items-center justify-center rounded-full bg-emerald-100">
                <UserCheck className="size-3 text-emerald-700" aria-hidden />
            </span>
            {row.userName}
        </span>
    ) : (
        <span className="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
            <span className="flex size-5 items-center justify-center rounded-full bg-slate-100">
                <UserX className="size-3 text-slate-500" aria-hidden />
            </span>
            No sign-in
        </span>
    );
}

/**
 * Put the attendant on a pump of the open shift at the station being worked
 * in, or take them off one. Takes effect at once (not with Save).
 */
function PumpAssignment({
    attendant,
    pumps,
}: {
    attendant: Attendant;
    pumps: NonNullable<Pumps>;
}) {
    const [busy, setBusy] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const placed = attendant.stations.includes(pumps.branchId);
    const mine = attendant.onDuty.filter(
        (duty) => duty.branchId === pumps.branchId,
    );

    const done = {
        preserveScroll: true,
        preserveState: true,
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0] ?? 'That did not work.'),
        onFinish: () => setBusy(null),
    };
    const put = (nozzleId: string) => {
        if (!pumps.shift) {
            return;
        }
        setBusy(nozzleId);
        setError(null);
        router.post(
            assign.url(pumps.shift.id),
            { attendant_id: attendant.id, nozzle_id: nozzleId },
            done,
        );
    };
    // A pump with two nozzles (petrol and diesel) usually goes to one attendant whole.
    const putPump = (pumpId: string) => {
        if (!pumps.shift) {
            return;
        }
        setBusy(pumpId);
        setError(null);
        router.post(
            assign.url(pumps.shift.id),
            { attendant_id: attendant.id, pump_id: pumpId },
            done,
        );
    };
    const wholePumps = Object.values(
        pumps.nozzles.reduce<
            Record<
                string,
                { id: string; code: string; ids: string[]; free: boolean }
            >
        >((acc, nozzle) => {
            if (!nozzle.pumpId) {
                return acc;
            }
            const row = (acc[nozzle.pumpId] ??= {
                id: nozzle.pumpId,
                code: nozzle.pump ?? 'Pump',
                ids: [],
                free: true,
            });
            row.ids.push(nozzle.id);
            const mineHere = nozzle.on.some(
                (on) => on.attendantId === attendant.id,
            );
            const othersHere = nozzle.on.some(
                (on) => on.attendantId !== attendant.id,
            );
            if (mineHere || (othersHere && !pumps.sharedPumps)) {
                row.free = false;
            }
            return acc;
        }, {}),
    ).filter((pump) => pump.ids.length > 1 && pump.free);
    const remove = (assignmentId: string, nozzleId: string) => {
        if (!pumps.shift) {
            return;
        }
        setBusy(nozzleId);
        setError(null);
        router.delete(unassign.url([pumps.shift.id, assignmentId]), done);
    };

    return (
        <section className="grid gap-3 rounded-lg border bg-slate-50 p-4">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h3 className="text-sm font-semibold text-slate-700">
                    Pump assignment
                </h3>
                <p className="text-xs text-muted-foreground">
                    {pumps.station}
                    {pumps.shift ? ` · shift ${pumps.shift.number}` : ''}
                </p>
            </div>
            {!attendant.active ? (
                <p className="text-sm text-muted-foreground">
                    Inactive attendants cannot be put on a pump.
                </p>
            ) : !pumps.shift ? (
                <p className="text-sm text-muted-foreground">
                    No shift is open at {pumps.station}. Open one under Shifts,
                    then assign pumps.
                </p>
            ) : !placed ? (
                <p className="text-sm text-amber-800">
                    {attendant.name} does not work at {pumps.station}. Tick it
                    under Works at and save, then assign a pump.
                </p>
            ) : pumps.nozzles.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No active pumps at {pumps.station}.
                </p>
            ) : (
                <>
                    {wholePumps.length > 0 && (
                        <div className="flex flex-wrap gap-2">
                            {wholePumps.map((pump) => (
                                <Button
                                    key={pump.id}
                                    type="button"
                                    size="sm"
                                    disabled={busy !== null}
                                    onClick={() => putPump(pump.id)}
                                >
                                    Put on all of {pump.code} ({pump.ids.length}{' '}
                                    nozzles)
                                </Button>
                            ))}
                        </div>
                    )}
                    <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        {pumps.nozzles.map((nozzle) => {
                            const duty = mine.find(
                                (row) => row.pump === nozzle.code,
                            );
                            const others = nozzle.on.filter(
                                (row) => row.attendantId !== attendant.id,
                            );
                            const taken =
                                others.length > 0 && !pumps.sharedPumps;
                            return (
                                <div
                                    key={nozzle.id}
                                    className={cn(
                                        'flex flex-col gap-2 rounded-lg border bg-white p-3',
                                        duty &&
                                            'border-emerald-300 bg-emerald-50',
                                    )}
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="font-semibold">
                                                {nozzle.code}
                                            </p>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {[nozzle.pump, nozzle.product]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </p>
                                        </div>
                                        {duty ? (
                                            <Pill tone="success">On it</Pill>
                                        ) : taken ? (
                                            <Pill tone="neutral">Taken</Pill>
                                        ) : (
                                            <Pill tone="info">Free</Pill>
                                        )}
                                    </div>
                                    {others.length > 0 && (
                                        <p className="text-xs text-muted-foreground">
                                            {others
                                                .map((row) => row.name)
                                                .join(', ')}
                                        </p>
                                    )}
                                    {duty ? (
                                        pumps.canRemove && (
                                            <button
                                                type="button"
                                                disabled={busy !== null}
                                                onClick={() =>
                                                    remove(
                                                        duty.assignmentId,
                                                        nozzle.id,
                                                    )
                                                }
                                                className="inline-flex h-8 items-center justify-center rounded-md border border-red-200 bg-white px-3 text-xs font-semibold text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400"
                                            >
                                                {busy === nozzle.id
                                                    ? 'Removing…'
                                                    : 'Take off this pump'}
                                            </button>
                                        )
                                    ) : (
                                        <button
                                            type="button"
                                            disabled={busy !== null || taken}
                                            onClick={() => put(nozzle.id)}
                                            className="inline-flex h-8 items-center justify-center rounded-md bg-primary px-3 text-xs font-semibold text-primary-foreground shadow-sm hover:shadow-md disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-500 disabled:shadow-none"
                                        >
                                            {busy === nozzle.id
                                                ? 'Assigning…'
                                                : 'Assign'}
                                        </button>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </>
            )}
            {error && <p className="text-sm text-destructive">{error}</p>}
        </section>
    );
}
