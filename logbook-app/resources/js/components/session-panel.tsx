import { router } from '@inertiajs/react';
import { ArrowRightLeft, Gauge, NotebookPen, Pause, Play } from 'lucide-react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { SelectField, TextField } from '@/components/fields';
import { formatDateTime } from '@/lib/logbook';
import { sessionEvents } from '@/routes/entries';
import { answer } from '@/routes/session-events';

/** ADR-0037 A10: a session entry's state, events and handover. */
export type Session = {
    state: 'running' | 'paused' | 'waiting' | 'ended';
    startedAt: string;
    endedAt: string | null;
    pausedSeconds: number;
    workedSeconds: number;
    holder: { id: string; name: string };
    pending: {
        id: string;
        to: string;
        toName: string;
        from: string;
        fromName: string;
        note: string | null;
    } | null;
    canRecord: boolean;
    canAnswer: boolean;
    canWithdraw: boolean;
    events: {
        id: string;
        type: 'pause' | 'resume' | 'reading' | 'note' | 'handover';
        label: string;
        at: string;
        by: string;
        note: string | null;
        field: string | null;
        fieldLabel: string | null;
        value: string | null;
        to: string | null;
        answer: string | null;
    }[];
};

const STATE: Record<Session['state'], string> = {
    running: 'Running',
    paused: 'Paused',
    waiting: 'Waiting for the handover to be accepted',
    ended: 'Ended',
};

const ANSWER: Record<string, string> = {
    accepted: 'accepted',
    declined: 'declined',
    cancelled: 'withdrawn',
};

/** "2 h 05 min", "45 min". */
export function duration(seconds: number): string {
    const minutes = Math.floor(seconds / 60);
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return h > 0 ? `${h} h ${String(m).padStart(2, '0')} min` : `${m} min`;
}

export function SessionPanel({
    entryId,
    session,
    numberFields,
    receivers,
}: {
    entryId: string;
    session: Session;
    /** The sheet's number fields, for intermediate readings. */
    numberFields: { value: string; label: string }[];
    receivers: { value: string; label: string }[];
}) {
    const [mode, setMode] = useState<'reading' | 'note' | 'handover' | null>(
        null,
    );
    const [form, setForm] = useState({
        field: numberFields[0]?.value ?? '',
        value: '',
        note: '',
        to_user_id: '',
    });
    const [busy, setBusy] = useState(false);

    const send = (data: Record<string, string>) => {
        setBusy(true);
        router.post(sessionEvents(entryId).url, data, {
            preserveScroll: true,
            onSuccess: () => {
                setMode(null);
                setForm((f) => ({ ...f, value: '', note: '', to_user_id: '' }));
            },
            onFinish: () => setBusy(false),
        });
    };
    const reply = (
        id: string,
        value: 'accepted' | 'declined' | 'cancelled',
    ) => {
        setBusy(true);
        router.post(
            answer(id).url,
            { answer: value },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <Panel>
            <PanelHeader
                title="Session"
                description={`${STATE[session.state]} · held by ${session.holder.name}`}
            />
            <PanelBody className="grid gap-4">
                <dl className="grid gap-3 text-sm sm:grid-cols-3">
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            Started
                        </dt>
                        <dd>{formatDateTime(session.startedAt)}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            {session.endedAt ? 'Worked' : 'Worked so far'}
                        </dt>
                        <dd className="tabular-nums">
                            {duration(session.workedSeconds)}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            Paused
                        </dt>
                        <dd className="tabular-nums">
                            {duration(session.pausedSeconds)}
                        </dd>
                    </div>
                </dl>

                {session.pending && (
                    <div className="grid gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                        <p>
                            {session.pending.fromName} hands this session to{' '}
                            {session.pending.toName}
                            {session.pending.note
                                ? `: ${session.pending.note}`
                                : '.'}{' '}
                            Nobody changes it until it is answered.
                        </p>
                        <div className="flex flex-wrap gap-2">
                            {session.canAnswer && (
                                <>
                                    <Button
                                        size="sm"
                                        disabled={busy}
                                        onClick={() =>
                                            reply(
                                                session.pending!.id,
                                                'accepted',
                                            )
                                        }
                                    >
                                        Accept and carry it on
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            reply(
                                                session.pending!.id,
                                                'declined',
                                            )
                                        }
                                    >
                                        Decline
                                    </Button>
                                </>
                            )}
                            {session.canWithdraw && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() =>
                                        reply(session.pending!.id, 'cancelled')
                                    }
                                >
                                    Withdraw the handover
                                </Button>
                            )}
                        </div>
                    </div>
                )}

                {session.canRecord && (
                    <div className="flex flex-wrap gap-2">
                        {session.state === 'paused' ? (
                            <Button
                                size="sm"
                                disabled={busy}
                                onClick={() => send({ type: 'resume' })}
                            >
                                <Play /> Resume
                            </Button>
                        ) : (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => send({ type: 'pause' })}
                            >
                                <Pause /> Pause
                            </Button>
                        )}
                        {numberFields.length > 0 && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setMode('reading')}
                            >
                                <Gauge /> Add a reading
                            </Button>
                        )}
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setMode('note')}
                        >
                            <NotebookPen /> Add a note
                        </Button>
                        {receivers.length > 0 && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setMode('handover')}
                            >
                                <ArrowRightLeft /> Hand over
                            </Button>
                        )}
                    </div>
                )}

                {mode !== null && (
                    <form
                        className="grid gap-3 rounded-md border p-3 sm:grid-cols-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            send(
                                mode === 'reading'
                                    ? {
                                          type: 'reading',
                                          field: form.field,
                                          value: form.value,
                                      }
                                    : mode === 'note'
                                      ? { type: 'note', note: form.note }
                                      : {
                                            type: 'handover',
                                            to_user_id: form.to_user_id,
                                            note: form.note,
                                        },
                            );
                        }}
                    >
                        {mode === 'reading' && (
                            <>
                                <SelectField
                                    label="Reading of"
                                    value={form.field}
                                    onChange={(field) =>
                                        setForm((f) => ({ ...f, field }))
                                    }
                                    options={numberFields}
                                />
                                <TextField
                                    label="Value"
                                    value={form.value}
                                    onChange={(value) =>
                                        setForm((f) => ({ ...f, value }))
                                    }
                                    inputMode="decimal"
                                />
                            </>
                        )}
                        {mode === 'handover' && (
                            <SelectField
                                label="Hand to"
                                value={form.to_user_id}
                                onChange={(to_user_id) =>
                                    setForm((f) => ({ ...f, to_user_id }))
                                }
                                options={receivers}
                                empty="Choose a member"
                            />
                        )}
                        {mode !== 'reading' && (
                            <TextField
                                label={
                                    mode === 'note'
                                        ? 'Note'
                                        : 'Note for them (optional)'
                                }
                                value={form.note}
                                onChange={(note) =>
                                    setForm((f) => ({ ...f, note }))
                                }
                                className={
                                    mode === 'note' ? 'sm:col-span-2' : ''
                                }
                            />
                        )}
                        <div className="flex gap-2 sm:col-span-2">
                            <Button type="submit" size="sm" disabled={busy}>
                                {mode === 'handover'
                                    ? 'Send handover'
                                    : 'Record'}
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() => setMode(null)}
                            >
                                Cancel
                            </Button>
                        </div>
                    </form>
                )}

                {session.events.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nothing recorded during the session yet.
                    </p>
                ) : (
                    <ol className="grid gap-2 border-l pl-4 text-sm">
                        {session.events.map((e) => (
                            <li key={e.id}>
                                <span className="font-medium">{e.label}</span>
                                <span className="text-muted-foreground">
                                    {' '}
                                    · {formatDateTime(e.at)} · {e.by}
                                </span>
                                {e.type === 'reading' && (
                                    <p className="tabular-nums">
                                        {e.fieldLabel}: {e.value}
                                    </p>
                                )}
                                {e.type === 'handover' && (
                                    <p>
                                        To {e.to}
                                        {e.answer
                                            ? `, ${ANSWER[e.answer] ?? e.answer}`
                                            : ', waiting'}
                                    </p>
                                )}
                                {e.note && <p>{e.note}</p>}
                            </li>
                        ))}
                    </ol>
                )}
            </PanelBody>
        </Panel>
    );
}
