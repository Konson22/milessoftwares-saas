import { Head, useForm, usePage } from '@inertiajs/react';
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
import { ActionButton } from '@/components/actions';
import {
    Detail,
    Errors,
    SelectField,
    Status,
    TextArea,
    TextField,
} from '@/components/fields';
import type { Option } from '@/lib/procurement';
import { documents, qualification, update } from '@/routes/supplier/company';
import { revoke, store as invite } from '@/routes/supplier/company/contacts';
import type { Company } from './home';

type Props = {
    company: Company;
    details: Record<string, string | null>;
    compliance: {
        typeId: string;
        type: string;
        required: boolean;
        expires: boolean;
        state: string;
        expiresOn: string | null;
        note: string | null;
    }[];
    documentTypes: (Option & { expires: boolean })[];
    contacts:
        | {
              id: string;
              email: string;
              name: string | null;
              role: string;
              status: string;
              me: boolean;
          }[]
        | null;
    declarations: Record<string, string | boolean | null> | null;
    isAdmin: boolean;
};

/**
 * The supplier's own record (ADR-0044): contact details, compliance
 * documents (verified by the organization), qualification and, for its
 * administrators, who else acts for it. Name, registration and tax number
 * are changed by the organization only.
 */
export default function SupplierCompany({
    company,
    details,
    compliance,
    documentTypes,
    contacts,
    declarations,
    isAdmin,
}: Props) {
    const errors = usePage().props.errors as Record<string, string>;

    return (
        <>
            <Head title="Company" />
            <PageHeader
                title={company.name}
                description="Your company record here."
            />
            <div className="grid gap-6">
                <Errors
                    errors={
                        errors.qualification
                            ? { qualification: errors.qualification }
                            : {}
                    }
                />
                <Panel>
                    <PanelHeader title="Qualification" />
                    <PanelBody className="grid gap-3">
                        <dl className="grid gap-4 sm:grid-cols-3">
                            <Detail label="Status">
                                <Status value={company.qualification} />
                            </Detail>
                            <Detail label="Valid until">
                                {company.qualifiedUntil}
                            </Detail>
                            <Detail label="Note from the organization">
                                {company.qualificationNote}
                            </Detail>
                        </dl>
                        {isAdmin && company.qualification !== 'pending' && (
                            <div>
                                <ActionButton
                                    url={qualification().url}
                                    label="Ask for review"
                                    variant="outline"
                                />
                            </div>
                        )}
                    </PanelBody>
                </Panel>

                <Panel>
                    <PanelHeader
                        title="Documents"
                        description="Upload each document asked for; the organization verifies it."
                    />
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Document</TableHead>
                                <TableHead>State</TableHead>
                                <TableHead>Expires</TableHead>
                                <TableHead>Note</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {compliance.map((row) => (
                                <TableRow key={row.typeId}>
                                    <TableCell>
                                        {row.type}
                                        {row.required && (
                                            <span className="ml-1 text-xs text-muted-foreground">
                                                required
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <Status value={row.state} />
                                    </TableCell>
                                    <TableCell>
                                        {row.expiresOn ?? '—'}
                                    </TableCell>
                                    <TableCell>{row.note ?? ''}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    {isAdmin && (
                        <PanelBody>
                            <Upload types={documentTypes} />
                        </PanelBody>
                    )}
                </Panel>

                {isAdmin && <Details details={details} />}

                {declarations && (
                    <Panel>
                        <PanelHeader
                            title="Declarations"
                            description={`By ${declarations.declared_by ?? ''}, ${declarations.declared_at ?? ''}`}
                        />
                        <PanelBody className="grid gap-1 text-sm">
                            <p>
                                Code of conduct, anti-fraud, no exclusion and
                                conflicts: declared.
                            </p>
                            {declarations.conflicts && (
                                <p>
                                    Conflicts: {String(declarations.conflicts)}
                                </p>
                            )}
                            {declarations.sustainability && (
                                <p>
                                    Environmental and social:{' '}
                                    {String(declarations.sustainability)}
                                </p>
                            )}
                        </PanelBody>
                    </Panel>
                )}

                {contacts && <Contacts contacts={contacts} />}
            </div>
        </>
    );
}

function Upload({ types }: { types: (Option & { expires: boolean })[] }) {
    const form = useForm<{
        type_id: string;
        file: File | null;
        reference: string;
        issued_on: string;
        expires_on: string;
    }>({
        type_id: types[0]?.value ?? '',
        file: null,
        reference: '',
        issued_on: '',
        expires_on: '',
    });
    const expires = types.find((t) => t.value === form.data.type_id)?.expires;

    return (
        <form
            className="grid gap-3 sm:grid-cols-5 sm:items-end"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(documents().url, {
                    preserveScroll: true,
                    forceFormData: true,
                    onSuccess: () => form.reset(),
                });
            }}
        >
            <SelectField
                label="Document"
                value={form.data.type_id}
                onChange={(v) => form.setData('type_id', v)}
                options={types}
                error={form.errors.type_id}
            />
            <TextField
                label="Reference"
                value={form.data.reference}
                onChange={(v) => form.setData('reference', v)}
            />
            <TextField
                label="Issued on"
                type="date"
                value={form.data.issued_on}
                onChange={(v) => form.setData('issued_on', v)}
            />
            {expires && (
                <TextField
                    label="Expires on"
                    type="date"
                    value={form.data.expires_on}
                    onChange={(v) => form.setData('expires_on', v)}
                    error={form.errors.expires_on}
                />
            )}
            <div className="grid gap-1">
                <input
                    type="file"
                    aria-label="File"
                    className="text-sm"
                    onChange={(e) =>
                        form.setData('file', e.target.files?.[0] ?? null)
                    }
                />
                {form.errors.file && (
                    <p className="text-xs text-destructive">
                        {form.errors.file}
                    </p>
                )}
                <Button
                    type="submit"
                    size="sm"
                    disabled={form.processing || form.data.file === null}
                >
                    Upload
                </Button>
            </div>
        </form>
    );
}

function Details({ details }: { details: Record<string, string | null> }) {
    const form = useForm({
        contact_person: details.contact_person ?? '',
        email: details.email ?? '',
        phone: details.phone ?? '',
        address: details.address ?? '',
    });

    return (
        <Panel>
            <PanelHeader
                title="Contact details"
                description="Name, registration and tax number are changed by the organization."
            />
            <PanelBody>
                <form
                    className="grid gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put(update().url, { preserveScroll: true });
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-3">
                        <TextField
                            label="Contact person"
                            value={form.data.contact_person}
                            onChange={(v) => form.setData('contact_person', v)}
                        />
                        <TextField
                            label="Email"
                            type="email"
                            value={form.data.email}
                            onChange={(v) => form.setData('email', v)}
                            error={form.errors.email}
                        />
                        <TextField
                            label="Phone"
                            value={form.data.phone}
                            onChange={(v) => form.setData('phone', v)}
                        />
                    </div>
                    <TextArea
                        label="Address"
                        value={form.data.address}
                        onChange={(v) => form.setData('address', v)}
                        rows={2}
                    />
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            Save
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}

function Contacts({ contacts }: { contacts: NonNullable<Props['contacts']> }) {
    const form = useForm({ email: '', name: '', role: 'bidder' });

    return (
        <Panel>
            <PanelHeader
                title="People acting for the company"
                description="Administrators manage the company; bidders make offers."
            />
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Email</TableHead>
                        <TableHead>Role</TableHead>
                        <TableHead>Status</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {contacts.map((c) => (
                        <TableRow key={c.id}>
                            <TableCell>
                                {c.email}
                                {c.name && (
                                    <span className="ml-2 text-xs text-muted-foreground">
                                        {c.name}
                                    </span>
                                )}
                            </TableCell>
                            <TableCell>
                                {c.role === 'admin'
                                    ? 'Administrator'
                                    : 'Bidder'}
                            </TableCell>
                            <TableCell>
                                <Status value={c.status} />
                            </TableCell>
                            <TableCell className="text-right">
                                {!c.me && (
                                    <ActionButton
                                        url={revoke(c.id).url}
                                        label="Remove"
                                        variant="outline"
                                    />
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
            <PanelBody>
                <form
                    className="grid gap-3 sm:grid-cols-4 sm:items-end"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(invite().url, {
                            preserveScroll: true,
                            onSuccess: () => form.reset(),
                        });
                    }}
                >
                    <TextField
                        label="Email"
                        type="email"
                        value={form.data.email}
                        onChange={(v) => form.setData('email', v)}
                        error={form.errors.email}
                    />
                    <TextField
                        label="Name"
                        value={form.data.name}
                        onChange={(v) => form.setData('name', v)}
                    />
                    <SelectField
                        label="Role"
                        value={form.data.role}
                        onChange={(v) => form.setData('role', v)}
                        options={[
                            { value: 'bidder', label: 'Bidder' },
                            { value: 'admin', label: 'Administrator' },
                        ]}
                    />
                    <div>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            Invite
                        </Button>
                    </div>
                </form>
            </PanelBody>
        </Panel>
    );
}
