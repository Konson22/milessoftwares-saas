import { Form, Head, router } from '@inertiajs/react';
import { Field, Select } from '@/components/field';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { useCan } from '@/lib/access';
import { destroy, store, update } from '@/routes/notes';
import { notes as notesPage } from '@/routes/reports';

type Note = { id: string; title: string; body: string };

const textarea =
    'min-h-28 w-full rounded-md border border-input bg-card px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive';

/**
 * Narrative notes to the financial statements of one financial year (RFQ 5.1.14): accounting
 * policies, going concern, events after the period. Written by the organization; nothing posts.
 */
export default function Notes({
    years,
    yearId,
    notes,
}: {
    years: { id: string; name: string }[];
    yearId: string | null;
    notes: Note[];
}) {
    const edit = useCan()('finance.periods.manage');

    return (
        <>
            <Head title="Notes to the financial statements" />
            <PageHeader
                title="Notes to the financial statements"
                description="Policies and explanations that go with the statements of a financial year."
            />
            {years.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    Set up a financial year first (Periods).
                </p>
            ) : (
                <div className="grid max-w-3xl gap-4">
                    <Field id="note-year" label="Financial year">
                        <Select
                            id="note-year"
                            value={yearId ?? ''}
                            onChange={(event) =>
                                router.get(
                                    notesPage.url({
                                        query: { year: event.target.value },
                                    }),
                                )
                            }
                        >
                            {years.map((year) => (
                                <option key={year.id} value={year.id}>
                                    {year.name}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    {notes.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            No notes for this year yet.
                        </p>
                    )}
                    {notes.map((note, index) => (
                        <Panel key={note.id}>
                            <PanelHeader
                                title={`Note ${index + 1}: ${note.title}`}
                            />
                            <PanelBody>
                                {edit ? (
                                    <div className="grid gap-3">
                                        <Form
                                            {...update.form(note.id)}
                                            className="grid gap-3"
                                        >
                                            {({ errors, processing }) => (
                                                <>
                                                    <Field
                                                        id={`title-${note.id}`}
                                                        label="Title"
                                                        error={errors.title}
                                                    >
                                                        <Input
                                                            id={`title-${note.id}`}
                                                            name="title"
                                                            defaultValue={
                                                                note.title
                                                            }
                                                            maxLength={150}
                                                            required
                                                        />
                                                    </Field>
                                                    <Field
                                                        id={`body-${note.id}`}
                                                        label="Text"
                                                        error={errors.body}
                                                    >
                                                        <textarea
                                                            id={`body-${note.id}`}
                                                            name="body"
                                                            defaultValue={
                                                                note.body
                                                            }
                                                            maxLength={10000}
                                                            className={textarea}
                                                            required
                                                        />
                                                    </Field>
                                                    <div>
                                                        <Button
                                                            type="submit"
                                                            size="sm"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Save
                                                        </Button>
                                                    </div>
                                                </>
                                            )}
                                        </Form>
                                        <Form {...destroy.form(note.id)}>
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                size="sm"
                                            >
                                                Remove note
                                            </Button>
                                        </Form>
                                    </div>
                                ) : (
                                    <p className="text-sm whitespace-pre-wrap">
                                        {note.body}
                                    </p>
                                )}
                            </PanelBody>
                        </Panel>
                    ))}
                    {edit && yearId && (
                        <Panel>
                            <PanelHeader title="Add a note" />
                            <PanelBody>
                                <Form
                                    {...store.form()}
                                    resetOnSuccess
                                    className="grid gap-3"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="fiscal_year_id"
                                                value={yearId}
                                            />
                                            <Field
                                                id="new-title"
                                                label="Title"
                                                error={errors.title}
                                            >
                                                <Input
                                                    id="new-title"
                                                    name="title"
                                                    maxLength={150}
                                                    required
                                                />
                                            </Field>
                                            <Field
                                                id="new-body"
                                                label="Text"
                                                error={errors.body}
                                            >
                                                <textarea
                                                    id="new-body"
                                                    name="body"
                                                    maxLength={10000}
                                                    className={textarea}
                                                    required
                                                />
                                            </Field>
                                            <div>
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    disabled={processing}
                                                >
                                                    Add note
                                                </Button>
                                            </div>
                                        </>
                                    )}
                                </Form>
                            </PanelBody>
                        </Panel>
                    )}
                </div>
            )}
        </>
    );
}
