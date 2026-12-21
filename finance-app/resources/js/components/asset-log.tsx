import { Form } from '@inertiajs/react';
import { Amount } from '@/components/amount';
import { Field, Select } from '@/components/field';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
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
import { log } from '@/routes/fixed-assets';

export type AssetEventRow = {
    id: string;
    kind: 'maintenance' | 'verification';
    on: string;
    summary: string;
    byWhom: string | null;
    costMinor: number | null;
    nextDueOn: string | null;
    outcome: 'found' | 'damaged' | 'missing' | 'moved' | null;
    foundLocation: string | null;
};

const OUTCOMES = {
    found: 'Found, in order',
    damaged: 'Found, damaged',
    moved: 'Found elsewhere',
    missing: 'Not found',
};

/**
 * The maintenance and physical verification log of one asset: entries are only
 * added. Money spent on repairs is entered as a bill or journal as usual.
 */
export function AssetLog({
    assetId,
    events,
    today,
    canManage,
}: {
    assetId: string;
    events: AssetEventRow[];
    today: string;
    canManage: boolean;
}) {
    return (
        <Panel className="mt-3">
            <PanelHeader
                title="Maintenance and verification"
                description="Services, repairs and physical checks of this asset. Entries are added, never changed."
            />
            {canManage && (
                <PanelBody>
                    <Form
                        {...log.form(assetId)}
                        resetOnSuccess
                        className="grid gap-3"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                    <Field
                                        id="log_kind"
                                        label="What"
                                        error={errors.kind}
                                    >
                                        <Select
                                            id="log_kind"
                                            name="kind"
                                            defaultValue="maintenance"
                                        >
                                            <option value="maintenance">
                                                Maintenance or repair
                                            </option>
                                            <option value="verification">
                                                Physical verification
                                            </option>
                                        </Select>
                                    </Field>
                                    <Field
                                        id="log_event_on"
                                        label="Date"
                                        error={errors.event_on}
                                    >
                                        <Input
                                            id="log_event_on"
                                            name="event_on"
                                            type="date"
                                            defaultValue={today}
                                            max={today}
                                            required
                                        />
                                    </Field>
                                    <Field
                                        id="log_by_whom"
                                        label="By (person or workshop)"
                                        error={errors.by_whom}
                                    >
                                        <Input
                                            id="log_by_whom"
                                            name="by_whom"
                                        />
                                    </Field>
                                </div>
                                <Field
                                    id="log_summary"
                                    label="What was done or found"
                                    error={errors.summary}
                                >
                                    <Input
                                        id="log_summary"
                                        name="summary"
                                        required
                                    />
                                </Field>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <Field
                                        id="log_cost"
                                        label="Cost (maintenance, for the record)"
                                        error={errors.cost}
                                    >
                                        <Input
                                            id="log_cost"
                                            name="cost"
                                            inputMode="decimal"
                                            className="text-right tabular-nums"
                                        />
                                    </Field>
                                    <Field
                                        id="log_next_due_on"
                                        label="Next service due (maintenance)"
                                        error={errors.next_due_on}
                                    >
                                        <Input
                                            id="log_next_due_on"
                                            name="next_due_on"
                                            type="date"
                                        />
                                    </Field>
                                    <Field
                                        id="log_outcome"
                                        label="Result (verification)"
                                        error={errors.outcome}
                                    >
                                        <Select
                                            id="log_outcome"
                                            name="outcome"
                                            defaultValue=""
                                        >
                                            <option value="" />
                                            {Object.entries(OUTCOMES).map(
                                                ([value, label]) => (
                                                    <option
                                                        key={value}
                                                        value={value}
                                                    >
                                                        {label}
                                                    </option>
                                                ),
                                            )}
                                        </Select>
                                    </Field>
                                    <Field
                                        id="log_found_location"
                                        label="Where it was found (verification)"
                                        error={errors.found_location}
                                    >
                                        <Input
                                            id="log_found_location"
                                            name="found_location"
                                        />
                                    </Field>
                                </div>
                                <div>
                                    <Button type="submit" disabled={processing}>
                                        Add to the log
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </PanelBody>
            )}
            {events.length > 0 && (
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Date</TableHead>
                                <TableHead>What</TableHead>
                                <TableHead>Details</TableHead>
                                <TableHead className="text-right">
                                    Cost
                                </TableHead>
                                <TableHead>Next due</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {events.map((event) => (
                                <TableRow key={event.id}>
                                    <TableCell className="tabular-nums">
                                        {event.on}
                                    </TableCell>
                                    <TableCell>
                                        {event.kind === 'maintenance'
                                            ? 'Maintenance'
                                            : `Verified: ${event.outcome ? OUTCOMES[event.outcome] : ''}`}
                                    </TableCell>
                                    <TableCell className="text-xs">
                                        {event.summary}
                                        <div className="text-muted-foreground">
                                            {[
                                                event.byWhom,
                                                event.foundLocation &&
                                                    `at ${event.foundLocation}`,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {event.costMinor !== null && (
                                            <Amount minor={event.costMinor} />
                                        )}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {event.nextDueOn}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
        </Panel>
    );
}
