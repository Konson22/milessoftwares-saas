import { useForm } from '@inertiajs/react';
import { Button } from '@miles/ui/components/ui/button';
import { ModalButton } from '@/components/dialogs';
import { Field, Notice, Select, TextArea } from '@/components/ui';
import { appUrl } from '@/lib/url';

/** Approve with an optional note. */
export function ApproveButton({
    id,
    reference,
    size = 'sm',
}: {
    id: number;
    reference: string | null;
    size?: 'sm' | 'default';
}) {
    return (
        <ModalButton
            label="Approve"
            title={`Approve ${reference ?? 'booking'}`}
            size={size}
            maxWidth="md"
        >
            {(close) => <ApproveForm id={id} close={close} />}
        </ModalButton>
    );
}

function ApproveForm({ id, close }: { id: number; close: () => void }) {
    const form = useForm({ note: '' });

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(appUrl(`/bookings/${id}/approve`), {
                    preserveScroll: true,
                    onSuccess: close,
                    onFinish: () => undefined,
                });
            }}
        >
            <p className="text-sm text-muted-foreground">
                Availability is checked again at the moment you approve. If
                another meeting was confirmed in the meantime, approval is
                refused.
            </p>
            <Field
                label="Note to the organizer (optional)"
                error={form.errors.note}
            >
                <TextArea
                    value={form.data.note}
                    onChange={(e) => form.setData('note', e.target.value)}
                />
            </Field>
            {Object.keys(form.errors).length > 0 && !form.errors.note && (
                <Notice tone="warning">{Object.values(form.errors)[0]}</Notice>
            )}
            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={close}>
                    Cancel
                </Button>
                <Button type="submit" disabled={form.processing}>
                    Approve booking
                </Button>
            </div>
        </form>
    );
}

/** Reject: a reason is required. */
export function RejectButton({
    id,
    reference,
    size = 'sm',
}: {
    id: number;
    reference: string | null;
    size?: 'sm' | 'default';
}) {
    return (
        <ModalButton
            label="Reject"
            title={`Reject ${reference ?? 'booking'}`}
            variant="outline"
            size={size}
            maxWidth="md"
        >
            {(close) => <RejectForm id={id} close={close} />}
        </ModalButton>
    );
}

function RejectForm({ id, close }: { id: number; close: () => void }) {
    const form = useForm({ reason: '' });

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(appUrl(`/bookings/${id}/reject`), {
                    preserveScroll: true,
                    onSuccess: close,
                });
            }}
        >
            <Field
                label="Reason for rejection"
                required
                error={form.errors.reason}
                hint="The organizer sees this reason."
            >
                <TextArea
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    required
                    minLength={3}
                />
            </Field>
            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={close}>
                    Back
                </Button>
                <Button
                    type="submit"
                    variant="destructive"
                    disabled={form.processing}
                >
                    Reject request
                </Button>
            </div>
        </form>
    );
}

/** Cancel one booking or, for a series, this and later or all occurrences. */
export function CancelButton({
    id,
    reference,
    needsReason,
    recurring,
    policyNote,
}: {
    id: number;
    reference: string | null;
    needsReason: boolean;
    recurring: boolean;
    policyNote?: string;
}) {
    return (
        <ModalButton
            label="Cancel booking"
            title={`Cancel ${reference ?? 'booking'}`}
            variant="outline"
            maxWidth="md"
        >
            {(close) => (
                <CancelForm
                    id={id}
                    close={close}
                    needsReason={needsReason}
                    recurring={recurring}
                    policyNote={policyNote}
                />
            )}
        </ModalButton>
    );
}

function CancelForm({
    id,
    close,
    needsReason,
    recurring,
    policyNote,
}: {
    id: number;
    close: () => void;
    needsReason: boolean;
    recurring: boolean;
    policyNote?: string;
}) {
    const form = useForm({ reason: '', scope: 'single' });

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(appUrl(`/bookings/${id}/cancel`), {
                    preserveScroll: true,
                    onSuccess: close,
                });
            }}
        >
            <p className="text-sm text-muted-foreground">
                What it booked becomes available again. The cancellation is
                recorded and cannot be undone.
                {policyNote ? ` ${policyNote}` : ''}
            </p>
            {recurring && (
                <Field label="Cancel">
                    <Select
                        value={form.data.scope}
                        onChange={(e) => form.setData('scope', e.target.value)}
                    >
                        <option value="single">This occurrence only</option>
                        <option value="future">
                            This and all later occurrences
                        </option>
                        <option value="all">
                            Every upcoming occurrence of the series
                        </option>
                    </Select>
                </Field>
            )}
            <Field
                label={
                    needsReason
                        ? 'Reason (required when cancelling for someone else)'
                        : 'Reason (optional)'
                }
                required={needsReason}
                error={form.errors.reason}
            >
                <TextArea
                    value={form.data.reason}
                    onChange={(e) => form.setData('reason', e.target.value)}
                    required={needsReason}
                />
            </Field>
            {(form.errors as Record<string, string>).booking && (
                <Notice tone="warning">
                    {(form.errors as Record<string, string>).booking}
                </Notice>
            )}
            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={close}>
                    Keep booking
                </Button>
                <Button
                    type="submit"
                    variant="destructive"
                    disabled={form.processing}
                >
                    Cancel booking
                </Button>
            </div>
        </form>
    );
}
