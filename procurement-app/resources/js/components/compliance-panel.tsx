import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { SelectField, TextField } from '@/components/fields';
import { formatDate } from '@/lib/procurement';
import { download } from '@/routes/documents';
import { verify } from '@/routes/supplier-documents';
import { store as upload } from '@/routes/suppliers/compliance';

export type ComplianceRow = {
    typeId: string;
    type: string;
    required: boolean;
    expires: boolean;
    state: string;
    document: {
        id: string;
        fileId: string;
        version: number;
        reference: string | null;
        issuedOn: string | null;
        expiresOn: string | null;
        status: string;
        uploadedBy: string | null;
        verifiedBy: string | null;
        verificationNote: string | null;
    } | null;
};

const STATES: Record<
    string,
    {
        label: string;
        tone: 'success' | 'warning' | 'danger' | 'neutral' | 'info';
    }
> = {
    missing: { label: 'Missing', tone: 'neutral' },
    pending: { label: 'Waiting for verification', tone: 'info' },
    rejected: { label: 'Rejected', tone: 'danger' },
    expired: { label: 'Expired', tone: 'danger' },
    expiring: { label: 'Expiring soon', tone: 'warning' },
    verified: { label: 'Verified', tone: 'success' },
};

/**
 * A supplier's compliance documents (ADR-0041 D8): what is asked, where
 * each stands, upload of a new version, and verification by someone other
 * than the uploader.
 */
export function CompliancePanel({
    supplierId,
    rows,
    complete,
    types,
    canManage,
}: {
    supplierId: string;
    rows: ComplianceRow[];
    complete: boolean;
    types: { value: string; label: string; expires: boolean }[];
    canManage: boolean;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [adding, setAdding] = useState(false);
    const form = useForm<{
        type_id: string;
        file: File | null;
        reference: string;
        issued_on: string;
        expires_on: string;
    }>({
        type_id: '',
        file: null,
        reference: '',
        issued_on: '',
        expires_on: '',
    });
    const chosen = types.find((t) => t.value === form.data.type_id);
    // Rejecting asks for the reason inline (no browser dialogs).
    const [rejecting, setRejecting] = useState<string | null>(null);
    const [reason, setReason] = useState('');
    const decide = (
        id: string,
        decision: 'verified' | 'rejected',
        note?: string,
    ) =>
        router.post(
            verify(id).url,
            { decision, note: note || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setRejecting(null);
                    setReason('');
                },
            },
        );

    return (
        <Panel>
            <PanelHeader
                title="Compliance documents"
                description={
                    rows.length === 0
                        ? 'No documents are asked of suppliers yet: set them up under Supplier documents.'
                        : complete
                          ? 'Every required document is verified and in date.'
                          : 'Some required documents are missing, waiting, rejected or out of date.'
                }
            />
            <PanelBody className="grid gap-3">
                {rows.length > 0 && (
                    <ul className="divide-y rounded-md border text-sm">
                        {rows.map((r) => (
                            <li key={r.typeId} className="grid gap-1 px-3 py-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">
                                        {r.type}
                                    </span>
                                    {r.required && (
                                        <span className="text-xs text-muted-foreground">
                                            required
                                        </span>
                                    )}
                                    <StatusBadge
                                        tone={
                                            STATES[r.state]?.tone ?? 'neutral'
                                        }
                                    >
                                        {STATES[r.state]?.label ?? r.state}
                                    </StatusBadge>
                                </div>
                                {r.document && (
                                    <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                        <a
                                            href={
                                                download(r.document.fileId).url
                                            }
                                            className="underline"
                                        >
                                            Version {r.document.version}
                                        </a>
                                        {r.document.reference && (
                                            <span>
                                                Ref. {r.document.reference}
                                            </span>
                                        )}
                                        {r.document.expiresOn && (
                                            <span>
                                                expires{' '}
                                                {formatDate(
                                                    r.document.expiresOn,
                                                )}
                                            </span>
                                        )}
                                        <span>
                                            added by {r.document.uploadedBy}
                                        </span>
                                        {r.document.verifiedBy && (
                                            <span>
                                                {r.document.status ===
                                                'rejected'
                                                    ? 'rejected'
                                                    : 'verified'}{' '}
                                                by {r.document.verifiedBy}
                                                {r.document.verificationNote
                                                    ? `: ${r.document.verificationNote}`
                                                    : ''}
                                            </span>
                                        )}
                                        {canManage &&
                                            r.document.status === 'pending' && (
                                                <>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            decide(
                                                                r.document!.id,
                                                                'verified',
                                                            )
                                                        }
                                                    >
                                                        Verify
                                                    </Button>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            setRejecting(
                                                                r.document!.id,
                                                            )
                                                        }
                                                    >
                                                        Reject
                                                    </Button>
                                                </>
                                            )}
                                    </div>
                                )}
                                {r.document && rejecting === r.document.id && (
                                    <div className="flex flex-wrap items-end gap-2">
                                        <TextField
                                            label="Why is it rejected?"
                                            value={reason}
                                            onChange={setReason}
                                            error={errors.note}
                                        />
                                        <Button
                                            size="sm"
                                            variant="destructive"
                                            disabled={reason.trim() === ''}
                                            onClick={() =>
                                                decide(
                                                    r.document!.id,
                                                    'rejected',
                                                    reason,
                                                )
                                            }
                                        >
                                            Reject document
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => setRejecting(null)}
                                        >
                                            Cancel
                                        </Button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {errors.decision && (
                    <p className="text-sm text-destructive">
                        {errors.decision}
                    </p>
                )}
                {canManage && types.length > 0 && !adding && (
                    <div>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setAdding(true)}
                        >
                            Add a document
                        </Button>
                    </div>
                )}
                {canManage && adding && (
                    <form
                        className="grid gap-3 sm:grid-cols-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(upload(supplierId).url, {
                                forceFormData: true,
                                preserveScroll: true,
                                onSuccess: () => {
                                    form.reset();
                                    setAdding(false);
                                },
                            });
                        }}
                    >
                        <SelectField
                            label="Document"
                            value={form.data.type_id}
                            onChange={(v) => form.setData('type_id', v)}
                            options={types}
                            empty="Choose"
                            error={errors.type_id}
                        />
                        <label className="grid gap-1 text-sm">
                            <span className="font-medium">File</span>
                            <input
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx"
                                onChange={(e) =>
                                    form.setData(
                                        'file',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                            />
                            {errors.file && (
                                <span className="text-destructive">
                                    {errors.file}
                                </span>
                            )}
                        </label>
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
                        <TextField
                            label={
                                chosen?.expires
                                    ? 'Expires on (required)'
                                    : 'Expires on'
                            }
                            type="date"
                            value={form.data.expires_on}
                            onChange={(v) => form.setData('expires_on', v)}
                            error={errors.expires_on}
                        />
                        <div className="flex gap-2 sm:col-span-5">
                            <Button
                                type="submit"
                                disabled={form.processing || !form.data.file}
                            >
                                Upload
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setAdding(false)}
                            >
                                Cancel
                            </Button>
                        </div>
                    </form>
                )}
            </PanelBody>
        </Panel>
    );
}
