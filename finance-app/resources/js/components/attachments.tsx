import { Form } from '@inertiajs/react';
import { Paperclip, Upload } from 'lucide-react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { Select } from '@/components/field';
import { download, store } from '@/routes/attachments';

export type Attachment = {
    id: string;
    name: string;
    type: string | null;
    size: number;
    uploadedBy: string | null;
    uploadedAt: string;
};

/** The route word of each kind of record that carries documents. */
export type AttachmentSubjects =
    | 'journals'
    | 'bills'
    | 'invoices'
    | 'payment-requests'
    | 'grants'
    | 'bank-statements'
    | 'payroll-runs'
    | 'supplier-payments'
    | 'budgets'
    | 'petty-cash-vouchers'
    | 'advances'
    | 'customer-payments'
    | 'delivery-notes';

function sizeLabel(bytes: number): string {
    return bytes >= 1024 * 1024
        ? `${(bytes / 1024 / 1024).toFixed(1)} MB`
        : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/**
 * The record's documents as links, and a picker that attaches another one
 * when the member may. Documents are evidence: they cannot be removed.
 */
export function AttachmentList({
    subjects,
    id,
    attachments,
    canAttach,
}: {
    subjects: AttachmentSubjects;
    id: string;
    attachments: Attachment[];
    canAttach: boolean;
}) {
    return (
        <div className="grid gap-2">
            {attachments.length > 0 && (
                <ul className="grid gap-1 text-sm">
                    {attachments.map((attachment) => (
                        <li key={attachment.id}>
                            <a
                                href={download.url(attachment.id)}
                                className="inline-flex items-center gap-1.5 text-primary hover:underline"
                            >
                                <Paperclip
                                    className="size-3.5 shrink-0"
                                    aria-hidden
                                />
                                {attachment.name}
                            </a>{' '}
                            <span className="text-xs text-muted-foreground">
                                {attachment.type && `${attachment.type} · `}
                                {sizeLabel(attachment.size)}
                                {attachment.uploadedBy &&
                                    ` · ${attachment.uploadedBy}`}{' '}
                                · {attachment.uploadedAt.slice(0, 16)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {canAttach && (
                <Form
                    {...store.form({ subjects, id })}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="flex flex-wrap items-center gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <label
                                htmlFor={`attachment-${id}`}
                                className="sr-only"
                            >
                                Document to attach
                            </label>
                            <Input
                                id={`attachment-${id}`}
                                name="file"
                                type="file"
                                accept="application/pdf,image/*,.doc,.docx,.xls,.xlsx,.csv"
                                required
                                className="h-8 max-w-xs text-xs"
                            />
                            <Select
                                name="document_type"
                                aria-label="Document type"
                                className="h-8 w-36 text-xs"
                                defaultValue=""
                            >
                                <option value="">Document type</option>
                                <option value="contract">Contract</option>
                                <option value="delivery_note">
                                    Delivery note
                                </option>
                                <option value="receipt">Receipt</option>
                                <option value="approval">Approval</option>
                                <option value="other">Other</option>
                            </Select>
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={processing}
                            >
                                <Upload className="size-4" aria-hidden />
                                Attach
                            </Button>
                            {errors.file && (
                                <p
                                    role="alert"
                                    className="w-full text-xs text-destructive"
                                >
                                    {errors.file}
                                </p>
                            )}
                        </>
                    )}
                </Form>
            )}
            {attachments.length === 0 && !canAttach && (
                <p className="text-sm text-muted-foreground">No documents.</p>
            )}
        </div>
    );
}

/** The same list in its own panel, beside a document's details. */
export function AttachmentsPanel(props: {
    subjects: AttachmentSubjects;
    id: string;
    attachments: Attachment[];
    canAttach: boolean;
}) {
    return (
        <Panel>
            <PanelHeader
                title="Supporting documents"
                description="Invoices, receipts, contracts and approvals. PDF, Office files or photos, up to 10 MB."
            />
            <PanelBody>
                <AttachmentList {...props} />
            </PanelBody>
        </Panel>
    );
}
