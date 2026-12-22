import { Form, Head, Link } from '@inertiajs/react';
import { Wallet } from 'lucide-react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import { Field } from '@/components/field';
import { ReportActions } from '@/components/report-actions';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import {
    Panel,
    PanelBody,
    PanelHeader,
    PanelToolbar,
} from '@miles/ui/components/panel';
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
import { index, show } from '@/routes/advances';
import {
    store as storeStaff,
    update as updateStaff,
} from '@/routes/staff-members';

type Staff = {
    id: string;
    name: string;
    staffNumber: string | null;
    email: string | null;
    phone: string | null;
    payrollReference: string | null;
    active: boolean;
};

type Props = {
    rows: {
        id: string;
        number: string;
        staff: string;
        purpose: string;
        costCentre: string;
        project: string;
        paidOn: string;
        dueOn: string;
        daysOverdue: number;
        bucket: string;
        amountMinor: number;
        outstandingMinor: number;
    }[];
    buckets: Record<string, number>;
    byCostCentre: Record<string, number>;
    byProject: Record<string, number>;
    labels: Record<string, string>;
    registerMinor: number;
    ledgerMinor: number;
    staff: Staff[];
    pending: {
        id: string;
        advanceId: string;
        advance: string;
        staff: string;
        kind: string;
        totalMinor: number;
        submittedBy: string;
        settledOn: string;
    }[];
    settled: {
        id: string;
        number: string;
        staff: string;
        purpose: string;
        amountMinor: number;
        settledAt: string | null;
    }[];
};

/**
 * Staff advances: what each member of staff still has to account for, by
 * how long it is overdue, and the staff list advances are paid to.
 */
export default function Advances({
    rows,
    buckets,
    byCostCentre,
    byProject,
    labels,
    registerMinor,
    ledgerMinor,
    staff,
    pending,
    settled,
}: Props) {
    const can = useCan();
    const manage = can('finance.payments.prepare');

    return (
        <>
            <Head title="Staff advances" />
            <PageHeader
                title="Staff advances"
                description="Advances are paid as Employee advance payment requests. Each is accounted for with receipts and any cash returned, or written off, and someone else approves it."
            />

            <Panel className="mb-3">
                <PanelToolbar>
                    <ReportActions
                        route={index}
                        query={{}}
                        exports={[{ key: '1', title: 'Open advances' }]}
                    />
                </PanelToolbar>
                <PanelHeader title="Ageing" />
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {Object.entries(labels).map(([key, label]) => (
                                    <TableHead key={key} className="text-right">
                                        {label}
                                    </TableHead>
                                ))}
                                <TableHead className="text-right">
                                    Total
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow>
                                {Object.keys(labels).map((key) => (
                                    <TableCell key={key} className="text-right">
                                        <Amount minor={buckets[key] ?? 0} />
                                    </TableCell>
                                ))}
                                <TableCell className="text-right font-medium">
                                    <Amount minor={registerMinor} />
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
                <div className="grid gap-4 border-t px-4 py-3 text-sm sm:grid-cols-2">
                    {[
                        ['Outstanding by field office', byCostCentre],
                        ['Outstanding by project', byProject],
                    ].map(([title, totals]) => (
                        <dl key={title as string}>
                            <dt className="mb-1 text-xs font-medium text-muted-foreground">
                                {title as string}
                            </dt>
                            {Object.entries(
                                totals as Record<string, number>,
                            ).map(([name, minor]) => (
                                <dd
                                    key={name}
                                    className="flex justify-between gap-4"
                                >
                                    <span>{name}</span>
                                    <Amount minor={minor} />
                                </dd>
                            ))}
                        </dl>
                    ))}
                </div>
                <PanelBody>
                    <p className="text-sm text-muted-foreground">
                        Employee advances in the ledger:{' '}
                        <Amount minor={ledgerMinor} />.{' '}
                        {ledgerMinor === registerMinor ? (
                            'It agrees with the register.'
                        ) : (
                            <span className="text-amber-800">
                                It differs from the register by{' '}
                                <Amount minor={ledgerMinor - registerMinor} />:
                                advances recorded by Projects, paid before the
                                register, or posted by journal.
                            </span>
                        )}
                    </p>
                </PanelBody>
            </Panel>

            <Panel className="mb-3">
                <PanelHeader title="Open advances" />
                {rows.length === 0 ? (
                    <EmptyState icon={Wallet} title="No open advances">
                        Advances appear here once they are paid out.
                    </EmptyState>
                ) : (
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Advance</TableHead>
                                    <TableHead>Staff</TableHead>
                                    <TableHead>Purpose</TableHead>
                                    <TableHead>Field office</TableHead>
                                    <TableHead>Project</TableHead>
                                    <TableHead>Paid</TableHead>
                                    <TableHead>Account for by</TableHead>
                                    <TableHead className="text-right">
                                        Amount
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Outstanding
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell>
                                            <Link
                                                href={show(row.id)}
                                                className="font-medium underline-offset-2 hover:underline"
                                            >
                                                {row.number}
                                            </Link>
                                        </TableCell>
                                        <TableCell>{row.staff}</TableCell>
                                        <TableCell>{row.purpose}</TableCell>
                                        <TableCell>{row.costCentre}</TableCell>
                                        <TableCell>{row.project}</TableCell>
                                        <TableCell>{row.paidOn}</TableCell>
                                        <TableCell>
                                            {row.dueOn}{' '}
                                            {row.daysOverdue > 0 && (
                                                <StatusBadge
                                                    tone={
                                                        row.daysOverdue > 60
                                                            ? 'danger'
                                                            : 'warning'
                                                    }
                                                >
                                                    {row.daysOverdue} days
                                                    overdue
                                                </StatusBadge>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={row.amountMinor} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={row.outstandingMinor}
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
            </Panel>

            {pending.length > 0 && (
                <Panel className="mb-3">
                    <PanelHeader
                        title="Waiting for approval"
                        description="Open the advance to approve or reject."
                    />
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Advance</TableHead>
                                    <TableHead>Staff</TableHead>
                                    <TableHead>What</TableHead>
                                    <TableHead>Submitted by</TableHead>
                                    <TableHead className="text-right">
                                        Amount
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {pending.map((settlement) => (
                                    <TableRow key={settlement.id}>
                                        <TableCell>
                                            <Link
                                                href={show(
                                                    settlement.advanceId,
                                                )}
                                                className="font-medium underline-offset-2 hover:underline"
                                            >
                                                {settlement.advance}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            {settlement.staff}
                                        </TableCell>
                                        <TableCell>
                                            {settlement.kind === 'write_off'
                                                ? 'Write-off'
                                                : 'Accounting'}
                                        </TableCell>
                                        <TableCell>
                                            {settlement.submittedBy}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={settlement.totalMinor}
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </Panel>
            )}

            <Panel className="mb-3">
                <PanelHeader title="Staff" />
                {staff.length > 0 && (
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Name</TableHead>
                                    <TableHead>Staff number</TableHead>
                                    <TableHead>Contact</TableHead>
                                    <TableHead>Payroll reference</TableHead>
                                    <TableHead>Status</TableHead>
                                    {manage && <TableHead />}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {staff.map((person) => (
                                    <StaffRow
                                        key={person.id}
                                        person={person}
                                        manage={manage}
                                    />
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
                {manage && (
                    <PanelBody>
                        <Form
                            {...storeStaff.form()}
                            resetOnSuccess
                            className="flex flex-wrap items-end gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <StaffFields errors={errors} />
                                    <Button disabled={processing}>
                                        Add staff
                                    </Button>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                )}
            </Panel>

            {settled.length > 0 && (
                <Panel>
                    <PanelHeader title="Recently settled" />
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Advance</TableHead>
                                    <TableHead>Staff</TableHead>
                                    <TableHead>Purpose</TableHead>
                                    <TableHead>Field office</TableHead>
                                    <TableHead>Project</TableHead>
                                    <TableHead>Settled</TableHead>
                                    <TableHead className="text-right">
                                        Amount
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {settled.map((advance) => (
                                    <TableRow key={advance.id}>
                                        <TableCell>
                                            <Link
                                                href={show(advance.id)}
                                                className="underline-offset-2 hover:underline"
                                            >
                                                {advance.number}
                                            </Link>
                                        </TableCell>
                                        <TableCell>{advance.staff}</TableCell>
                                        <TableCell>{advance.purpose}</TableCell>
                                        <TableCell>
                                            {advance.settledAt}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={advance.amountMinor}
                                            />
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

function StaffFields({
    errors,
    person,
}: {
    errors: Record<string, string>;
    person?: Staff;
}) {
    const id = person?.id ?? 'new';

    return (
        <>
            <Field id={`name-${id}`} label="Name" error={errors.name}>
                <Input
                    id={`name-${id}`}
                    name="name"
                    required
                    maxLength={255}
                    defaultValue={person?.name}
                />
            </Field>
            <Field
                id={`number-${id}`}
                label="Staff number"
                error={errors.staff_number}
            >
                <Input
                    id={`number-${id}`}
                    name="staff_number"
                    maxLength={64}
                    defaultValue={person?.staffNumber ?? undefined}
                />
            </Field>
            <Field id={`email-${id}`} label="Email" error={errors.email}>
                <Input
                    id={`email-${id}`}
                    name="email"
                    type="email"
                    maxLength={255}
                    defaultValue={person?.email ?? undefined}
                />
            </Field>
            <Field id={`phone-${id}`} label="Phone" error={errors.phone}>
                <Input
                    id={`phone-${id}`}
                    name="phone"
                    maxLength={64}
                    defaultValue={person?.phone ?? undefined}
                />
            </Field>
            <Field
                id={`payroll-${id}`}
                label="Payroll reference"
                error={errors.payroll_reference}
            >
                <Input
                    id={`payroll-${id}`}
                    name="payroll_reference"
                    maxLength={64}
                    defaultValue={person?.payrollReference ?? undefined}
                />
            </Field>
        </>
    );
}

function StaffRow({ person, manage }: { person: Staff; manage: boolean }) {
    const [editing, setEditing] = useState(false);

    if (editing) {
        return (
            <TableRow>
                <TableCell colSpan={6}>
                    <Form
                        {...updateStaff.form(person.id)}
                        onSuccess={() => setEditing(false)}
                        className="flex flex-wrap items-end gap-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <StaffFields errors={errors} person={person} />
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="active"
                                        value="1"
                                        defaultChecked={person.active}
                                    />
                                    Active
                                </label>
                                <Button disabled={processing}>Save</Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => setEditing(false)}
                                >
                                    Cancel
                                </Button>
                            </>
                        )}
                    </Form>
                </TableCell>
            </TableRow>
        );
    }

    return (
        <TableRow>
            <TableCell className="font-medium">{person.name}</TableCell>
            <TableCell>{person.staffNumber}</TableCell>
            <TableCell>
                {[person.email, person.phone].filter(Boolean).join(', ')}
            </TableCell>
            <TableCell>{person.payrollReference}</TableCell>
            <TableCell>
                {person.active ? (
                    <StatusBadge tone="success">Active</StatusBadge>
                ) : (
                    <StatusBadge tone="neutral">Inactive</StatusBadge>
                )}
            </TableCell>
            {manage && (
                <TableCell className="text-right">
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setEditing(true)}
                    >
                        Edit
                    </Button>
                </TableCell>
            )}
        </TableRow>
    );
}
