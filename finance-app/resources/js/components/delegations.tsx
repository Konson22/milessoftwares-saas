import { Form } from '@inertiajs/react';
import { X } from 'lucide-react';
import { Amount } from '@/components/amount';
import { Field } from '@/components/field';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import {
    revoke as revokeDelegation,
    store as storeDelegation,
} from '@/routes/delegations';

export type Delegation = {
    id: string;
    from: string;
    to: string;
    startsOn: string;
    endsOn: string;
    maxMinor: number | null;
    reason: string;
    toMe: boolean;
    canRevoke: boolean;
};

/**
 * Approval handed to a colleague while an approver is away (payments or
 * journals, App\Finance\Delegations): the ones in force or coming, and for an
 * approver, a form to make one.
 */
export function Delegations({
    scope,
    delegations,
    canDelegate,
    today,
}: {
    scope: 'payment' | 'journal' | 'bill';
    delegations: Delegation[];
    canDelegate: boolean;
    today: string;
}) {
    if (!canDelegate && delegations.length === 0) {
        return null;
    }

    return (
        <Panel className="mt-3">
            <PanelHeader
                title={
                    scope === 'journal'
                        ? 'Journal approval delegations'
                        : scope === 'bill'
                          ? 'Bill approval delegations'
                          : 'Approval delegations'
                }
            />
            {delegations.length > 0 && (
                <div className="divide-y border-b">
                    {delegations.map((delegation) => (
                        <div
                            key={delegation.id}
                            className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
                        >
                            <div>
                                <span className="font-medium">
                                    {delegation.toMe
                                        ? `You approve for ${delegation.from}`
                                        : `${delegation.to} approves for ${delegation.from}`}
                                </span>
                                <div className="text-xs text-muted-foreground">
                                    {delegation.startsOn} to {delegation.endsOn}
                                    {delegation.maxMinor !== null && (
                                        <>
                                            {' '}
                                            · up to{' '}
                                            <Amount
                                                minor={delegation.maxMinor}
                                            />
                                        </>
                                    )}{' '}
                                    · {delegation.reason}
                                </div>
                            </div>
                            {delegation.canRevoke && (
                                <Form {...revokeDelegation.form(delegation.id)}>
                                    {({ processing, errors }) => (
                                        <>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                type="submit"
                                                disabled={processing}
                                            >
                                                <X
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                                Revoke
                                            </Button>
                                            {errors.delegation && (
                                                <p className="mt-1 text-xs text-destructive">
                                                    {errors.delegation}
                                                </p>
                                            )}
                                        </>
                                    )}
                                </Form>
                            )}
                        </div>
                    ))}
                </div>
            )}
            {canDelegate && (
                <PanelBody>
                    <Form
                        {...storeDelegation.form()}
                        resetOnSuccess
                        className="grid gap-3 sm:grid-cols-2 lg:grid-cols-6"
                    >
                        {({ processing, errors }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="scope"
                                    value={scope}
                                />
                                <Field
                                    id={`${scope}-delegate`}
                                    label="Colleague's email"
                                    error={errors.delegate ?? errors.scope}
                                    className="lg:col-span-2"
                                >
                                    <Input
                                        id={`${scope}-delegate`}
                                        name="delegate"
                                        type="email"
                                        required
                                    />
                                </Field>
                                <Field
                                    id={`${scope}-starts_on`}
                                    label="From"
                                    error={errors.starts_on}
                                >
                                    <Input
                                        id={`${scope}-starts_on`}
                                        name="starts_on"
                                        type="date"
                                        min={today}
                                        defaultValue={today}
                                        required
                                    />
                                </Field>
                                <Field
                                    id={`${scope}-ends_on`}
                                    label="To"
                                    error={errors.ends_on}
                                >
                                    <Input
                                        id={`${scope}-ends_on`}
                                        name="ends_on"
                                        type="date"
                                        min={today}
                                        required
                                    />
                                </Field>
                                <Field
                                    id={`${scope}-max`}
                                    label="Up to (blank: any)"
                                    error={errors.max}
                                    className="lg:col-span-2"
                                >
                                    <Input
                                        id={`${scope}-max`}
                                        name="max"
                                        inputMode="decimal"
                                    />
                                </Field>
                                <Field
                                    id={`${scope}-delegation-reason`}
                                    label="Reason"
                                    error={errors.reason}
                                    className="sm:col-span-2 lg:col-span-5"
                                >
                                    <Input
                                        id={`${scope}-delegation-reason`}
                                        name="reason"
                                        maxLength={255}
                                        required
                                    />
                                </Field>
                                <div className="flex items-end">
                                    <Button type="submit" disabled={processing}>
                                        Delegate approval
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </PanelBody>
            )}
        </Panel>
    );
}
