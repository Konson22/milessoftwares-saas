import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { FileSearch } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import {
    Check,
    Errors,
    SelectField,
    Status,
    TextArea,
    TextField,
} from '@/components/fields';
import { formatDateTime } from '@/lib/procurement';
import { register } from '@/routes/supplier';
import { show as showEvent } from '@/routes/supplier/events';
import { show as showOrder } from '@/routes/supplier/orders';

export type Company = {
    id: string;
    name: string;
    status: string;
    qualification: string;
    qualifiedUntil: string | null;
    qualificationNote: string | null;
    requireQualification: boolean;
};

type EventRow = {
    id: string;
    number: string;
    title: string;
    status: string;
    quotesDueAt: string | null;
    auction: string | null;
};

type Props = {
    company: Company | null;
    events?: EventRow[];
    opportunities?: EventRow[];
    orders?: {
        id: string;
        number: string;
        status: string;
        total: string;
        issuedAt: string | null;
        acknowledgedAt: string | null;
    }[];
    canRegister: boolean;
    emailVerified?: boolean;
    types: string[];
};

/**
 * The supplier's front door (ADR-0044): the competitions it is invited to,
 * those open to every qualified supplier, and its orders. Without a
 * company yet: register one (when the organization allows it), or follow
 * the invitation a colleague or the organization sent.
 */
export default function SupplierHome(props: Props) {
    if (props.company === null) {
        return <Register {...props} />;
    }
    const { company, events = [], opportunities = [], orders = [] } = props;

    return (
        <>
            <Head title="Supplier portal" />
            <PageHeader
                title={company.name}
                description="Competitions you are invited to or may join, and your orders."
            />
            <div className="grid gap-6">
                {company.status !== 'active' && (
                    <p className="rounded-md border px-3 py-2 text-sm">
                        Your company is not active here yet
                        {company.qualification === 'pending'
                            ? ': the organization is reviewing it.'
                            : '. Complete your documents and ask for review under Company.'}
                    </p>
                )}
                <EventsPanel
                    title="Your competitions"
                    rows={events}
                    empty="No invitations yet."
                />
                <EventsPanel
                    title="Open to all qualified suppliers"
                    rows={opportunities}
                    empty="Nothing published right now."
                />
                <Panel>
                    <PanelHeader title="Purchase orders" />
                    {orders.length === 0 ? (
                        <PanelBody>
                            <p className="text-sm text-muted-foreground">
                                No orders yet.
                            </p>
                        </PanelBody>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Order</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>Issued</TableHead>
                                    <TableHead>Acknowledged</TableHead>
                                    <TableHead className="text-right">
                                        Total
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {orders.map((o) => (
                                    <TableRow key={o.id}>
                                        <TableCell>
                                            <Link
                                                href={showOrder(o.id).url}
                                                className="font-medium hover:underline"
                                            >
                                                {o.number}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            <Status value={o.status} />
                                        </TableCell>
                                        <TableCell>
                                            {o.issuedAt ?? '—'}
                                        </TableCell>
                                        <TableCell>
                                            {o.acknowledgedAt ?? 'Not yet'}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {o.total}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </Panel>
            </div>
        </>
    );
}

function EventsPanel({
    title,
    rows,
    empty,
}: {
    title: string;
    rows: EventRow[];
    empty: string;
}) {
    return (
        <Panel>
            <PanelHeader title={title} />
            {rows.length === 0 ? (
                <EmptyState icon={FileSearch} title={empty} />
            ) : (
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Reference</TableHead>
                            <TableHead>Title</TableHead>
                            <TableHead>Status</TableHead>
                            <TableHead>Offers due</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((e) => (
                            <TableRow key={e.id}>
                                <TableCell>
                                    <Link
                                        href={showEvent(e.id).url}
                                        className="font-medium hover:underline"
                                    >
                                        {e.number}
                                    </Link>
                                </TableCell>
                                <TableCell>{e.title}</TableCell>
                                <TableCell>
                                    <Status value={e.status} />
                                    {e.auction && (
                                        <span className="ml-2 text-xs text-muted-foreground">
                                            Auction {e.auction}
                                        </span>
                                    )}
                                </TableCell>
                                <TableCell>
                                    {e.quotesDueAt
                                        ? formatDateTime(e.quotesDueAt)
                                        : '—'}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            )}
        </Panel>
    );
}

const DECLARATIONS: [string, string][] = [
    ['ethics', 'We follow the supplier code of conduct.'],
    [
        'anti_fraud',
        'We do not engage in fraud, corruption, collusion or coercion.',
    ],
    [
        'no_exclusion',
        'The company is not excluded, debarred or under sanctions.',
    ],
    ['conflicts_disclosed', 'Any conflict of interest is disclosed below.'],
];

function Register({ canRegister, emailVerified, types }: Props) {
    const errors = usePage().props.errors as Record<string, string>;
    const form = useForm({
        name: '',
        type: types[0] ?? 'company',
        contact_person: '',
        phone: '',
        address: '',
        country: '',
        registration_number: '',
        tax_number: '',
        declarations: {
            ethics: false,
            anti_fraud: false,
            no_exclusion: false,
            conflicts_disclosed: false,
            conflicts: '',
            sustainability: '',
        } as Record<string, boolean | string>,
    });
    const set = (key: string, value: boolean | string) =>
        form.setData('declarations', {
            ...form.data.declarations,
            [key]: value,
        });

    return (
        <>
            <Head title="Supplier portal" />
            <PageHeader
                title="Supplier portal"
                description="You do not act for a supplier here yet."
            />
            <div className="grid max-w-3xl gap-6">
                <Errors errors={errors.token ? { token: errors.token } : {}} />
                <p className="text-sm text-muted-foreground">
                    If your company is already a supplier, ask its portal
                    administrator or the organization for an invitation, then
                    open the link in it.
                </p>
                {canRegister && (
                    <Panel>
                        <PanelHeader
                            title="Register your company"
                            description="The organization reviews every registration before the company may compete."
                        />
                        <PanelBody>
                            {!emailVerified ? (
                                <p className="text-sm">
                                    Verify your email address on your account
                                    first, then sign in again.
                                </p>
                            ) : (
                                <form
                                    className="grid gap-4"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        form.post(register().url);
                                    }}
                                >
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <TextField
                                            label="Company name"
                                            value={form.data.name}
                                            onChange={(v) =>
                                                form.setData('name', v)
                                            }
                                            error={form.errors.name}
                                        />
                                        <SelectField
                                            label="Type"
                                            value={form.data.type}
                                            onChange={(v) =>
                                                form.setData('type', v)
                                            }
                                            options={types.map((t) => ({
                                                value: t,
                                                label: t.replace(/_/g, ' '),
                                            }))}
                                        />
                                        <TextField
                                            label="Contact person"
                                            value={form.data.contact_person}
                                            onChange={(v) =>
                                                form.setData(
                                                    'contact_person',
                                                    v,
                                                )
                                            }
                                        />
                                        <TextField
                                            label="Phone"
                                            value={form.data.phone}
                                            onChange={(v) =>
                                                form.setData('phone', v)
                                            }
                                        />
                                        <TextField
                                            label="Registration number"
                                            value={
                                                form.data.registration_number
                                            }
                                            onChange={(v) =>
                                                form.setData(
                                                    'registration_number',
                                                    v,
                                                )
                                            }
                                        />
                                        <TextField
                                            label="Tax number"
                                            value={form.data.tax_number}
                                            onChange={(v) =>
                                                form.setData('tax_number', v)
                                            }
                                            error={form.errors.tax_number}
                                        />
                                        <TextField
                                            label="Country (2 letters)"
                                            value={form.data.country}
                                            onChange={(v) =>
                                                form.setData('country', v)
                                            }
                                            error={form.errors.country}
                                        />
                                    </div>
                                    <TextArea
                                        label="Address"
                                        value={form.data.address}
                                        onChange={(v) =>
                                            form.setData('address', v)
                                        }
                                        rows={2}
                                    />
                                    <div className="grid gap-2">
                                        <p className="text-sm font-medium">
                                            Declarations
                                        </p>
                                        {DECLARATIONS.map(([key, label]) => (
                                            <div key={key}>
                                                <Check
                                                    label={label}
                                                    checked={
                                                        form.data.declarations[
                                                            key
                                                        ] === true
                                                    }
                                                    onChange={(v) =>
                                                        set(key, v)
                                                    }
                                                />
                                                {errors[
                                                    `declarations.${key}`
                                                ] && (
                                                    <p className="text-xs text-destructive">
                                                        {
                                                            errors[
                                                                `declarations.${key}`
                                                            ]
                                                        }
                                                    </p>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                    <TextArea
                                        label="Conflicts of interest (or none)"
                                        value={String(
                                            form.data.declarations.conflicts,
                                        )}
                                        onChange={(v) => set('conflicts', v)}
                                        rows={2}
                                    />
                                    <TextArea
                                        label="Environmental and social commitments (optional)"
                                        value={String(
                                            form.data.declarations
                                                .sustainability,
                                        )}
                                        onChange={(v) =>
                                            set('sustainability', v)
                                        }
                                        rows={2}
                                    />
                                    <div>
                                        <Button
                                            type="submit"
                                            disabled={form.processing}
                                        >
                                            Register
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </PanelBody>
                    </Panel>
                )}
            </div>
        </>
    );
}
