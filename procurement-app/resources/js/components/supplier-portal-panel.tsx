import { Link, useForm } from '@inertiajs/react';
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
import { Detail, SelectField, Status, TextField } from '@/components/fields';
import { show as pool } from '@/routes/pools';
import { qualification } from '@/routes/suppliers';
import { revoke, store as invite } from '@/routes/suppliers/contacts';

export type SupplierPortal = {
    enabled: boolean;
    registeredVia: string;
    qualification: string;
    qualifiedUntil: string | null;
    qualificationNote: string | null;
    qualificationDecidedBy: string | null;
    declarations: Record<string, string | boolean | null> | null;
    contacts: {
        id: string;
        email: string;
        name: string | null;
        role: string;
        status: string;
    }[];
    pools: { poolId: string; pool: string; status: string }[];
};

/**
 * ADR-0044 on a supplier: its qualification (decided by someone who does
 * not act for it), its declarations, who acts for it in the portal, and
 * the pools it belongs to.
 */
export function SupplierPortalPanel({
    supplierId,
    portal,
    complianceComplete,
    canManage,
}: {
    supplierId: string;
    portal: SupplierPortal;
    complianceComplete: boolean;
    canManage: boolean;
}) {
    const decision = useForm({ decision: 'qualified', note: '' });
    const contact = useForm({ email: '', name: '', role: 'admin' });

    return (
        <Panel>
            <PanelHeader
                title="Qualification and supplier portal"
                description={
                    portal.registeredVia === 'portal'
                        ? 'Registered itself in the supplier portal.'
                        : undefined
                }
            />
            <PanelBody className="grid gap-4">
                <dl className="grid gap-4 sm:grid-cols-4">
                    <Detail label="Qualification">
                        <Status value={portal.qualification} />
                    </Detail>
                    <Detail label="Valid until">{portal.qualifiedUntil}</Detail>
                    <Detail label="Decided by">
                        {portal.qualificationDecidedBy}
                    </Detail>
                    <Detail label="Note">{portal.qualificationNote}</Detail>
                </dl>
                {portal.declarations && (
                    <p className="text-sm">
                        Declarations made by{' '}
                        {String(portal.declarations.declared_by ?? '')} on{' '}
                        {String(portal.declarations.declared_at ?? '').slice(
                            0,
                            10,
                        )}
                        {portal.declarations.conflicts
                            ? `; conflicts: ${String(portal.declarations.conflicts)}`
                            : ''}
                        {portal.declarations.sustainability
                            ? `; environmental and social: ${String(portal.declarations.sustainability)}`
                            : ''}
                    </p>
                )}
                {canManage && (
                    <form
                        className="grid gap-3 sm:grid-cols-4 sm:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            decision.post(qualification(supplierId).url, {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <SelectField
                            label="Decision"
                            value={decision.data.decision}
                            onChange={(v) => decision.setData('decision', v)}
                            options={[
                                { value: 'qualified', label: 'Qualify' },
                                { value: 'rejected', label: 'Do not qualify' },
                            ]}
                            error={decision.errors.decision}
                            hint={
                                complianceComplete
                                    ? undefined
                                    : 'Qualifying needs every required document verified and in date.'
                            }
                        />
                        <TextField
                            label="Note (needed if not qualified)"
                            value={decision.data.note}
                            onChange={(v) => decision.setData('note', v)}
                            error={decision.errors.note}
                            className="sm:col-span-2"
                        />
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={decision.processing}
                            >
                                Record decision
                            </Button>
                        </div>
                    </form>
                )}
                {portal.pools.length > 0 && (
                    <p className="text-sm">
                        Pools:{' '}
                        {portal.pools.map((p, i) => (
                            <span key={p.poolId}>
                                {i > 0 && ', '}
                                <Link
                                    href={pool(p.poolId).url}
                                    className="hover:underline"
                                >
                                    {p.pool}
                                </Link>{' '}
                                ({p.status})
                            </span>
                        ))}
                    </p>
                )}
                {portal.contacts.length > 0 && (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Portal user</TableHead>
                                <TableHead>Role</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {portal.contacts.map((c) => (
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
                                        {canManage &&
                                            c.status !== 'revoked' && (
                                                <ActionButton
                                                    url={
                                                        revoke([
                                                            supplierId,
                                                            c.id,
                                                        ]).url
                                                    }
                                                    label="Remove access"
                                                    variant="outline"
                                                />
                                            )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                {canManage && portal.enabled && (
                    <form
                        className="grid gap-3 sm:grid-cols-4 sm:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            contact.post(invite(supplierId).url, {
                                preserveScroll: true,
                                onSuccess: () => contact.reset(),
                            });
                        }}
                    >
                        <TextField
                            label="Invite to the portal (email)"
                            type="email"
                            value={contact.data.email}
                            onChange={(v) => contact.setData('email', v)}
                            error={contact.errors.email}
                        />
                        <TextField
                            label="Name"
                            value={contact.data.name}
                            onChange={(v) => contact.setData('name', v)}
                        />
                        <SelectField
                            label="Role"
                            value={contact.data.role}
                            onChange={(v) => contact.setData('role', v)}
                            options={[
                                { value: 'admin', label: 'Administrator' },
                                { value: 'bidder', label: 'Bidder' },
                            ]}
                        />
                        <div>
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={contact.processing}
                            >
                                Send invitation
                            </Button>
                        </div>
                    </form>
                )}
                {!portal.enabled && (
                    <p className="text-sm text-muted-foreground">
                        The supplier portal is closed; open it in Settings.
                    </p>
                )}
            </PanelBody>
        </Panel>
    );
}
