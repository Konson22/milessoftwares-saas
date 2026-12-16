import { Form, Head, Link } from '@inertiajs/react';
import { HandCoins } from 'lucide-react';
import { useState } from 'react';
import { Amount } from '@/components/amount';
import type { CurrencyOption } from '@/components/currency-fields';
import { Field, Select } from '@/components/field';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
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
import { useCan } from '@/lib/access';
import { useAmountStep } from '@/lib/format';
import { store as storeDonor } from '@/routes/donors';
import { funds, recognise, show, store } from '@/routes/grants';

export type GrantRow = {
    id: string;
    code: string;
    title: string;
    donor: string;
    startsOn: string | null;
    endsOn: string | null;
    recognition: 'on_spending' | 'on_receipt';
    closedAt: string | null;
    closeNote: string | null;
    currency: string | null;
    rate: string | null;
    agreementMinor: number | null;
    receivedMinor: number;
    spentMinor: number;
    recognisedMinor: number;
    deferredMinor: number;
    accruedMinor: number;
    restrictedMinor: number;
    remainingMinor: number | null;
    inGrant: {
        agreementMinor: number;
        receivedMinor: number;
        spentMinor: number | null;
        remainingMinor: number | null;
    } | null;
};

type Props = {
    grants: GrantRow[];
    donors: { id: string; name: string }[];
    enabled: boolean;
    currencies: CurrencyOption[];
    books: string;
    today: string;
};

export const RECOGNITION = {
    on_spending: 'As it is spent (deferred until then)',
    on_receipt: 'When received (unconditional)',
};

/**
 * Grants from donors: what was agreed, received, spent and earned.
 */
export default function Grants({
    grants,
    donors,
    enabled,
    currencies,
    books,
    today,
}: Props) {
    const can = useCan();
    const manage = can('finance.grants.manage');
    const [currency, setCurrency] = useState('');
    const step = useAmountStep(currency || null);

    return (
        <>
            <Head title="Grants" />
            <PageHeader
                title="Grants"
                description="Money received for a grant waits as deferred income and is earned as spending tagged with the grant happens, up to the agreed amount. Unconditional grants are income when received."
                actions={
                    <Button variant="outline" asChild>
                        <Link href={funds()}>Grant funds statement</Link>
                    </Button>
                }
            />

            {!enabled && (
                <p className="mb-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    Switch grants on under Cost centres & projects to add grants
                    and tag spending with them.
                </p>
            )}

            <Panel className="mb-3">
                <PanelHeader title="Grants" />
                {grants.length === 0 ? (
                    <EmptyState icon={HandCoins} title="No grants yet">
                        Add a donor, then a grant agreement.
                    </EmptyState>
                ) : (
                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Grant</TableHead>
                                    <TableHead>Donor</TableHead>
                                    <TableHead className="text-right">
                                        Agreed
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Received
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Spent
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Earned
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Deferred
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Due from donor
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {grants.map((grant) => (
                                    <TableRow key={grant.id}>
                                        <TableCell>
                                            <Link
                                                href={show(grant.id)}
                                                className="font-medium text-primary hover:underline"
                                            >
                                                {grant.code}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {grant.title}
                                                {grant.closedAt && ' · Closed'}
                                            </div>
                                        </TableCell>
                                        <TableCell>{grant.donor}</TableCell>
                                        <TableCell className="text-right">
                                            {grant.inGrant ? (
                                                <Amount
                                                    minor={
                                                        grant.inGrant
                                                            .agreementMinor
                                                    }
                                                    currency={grant.currency}
                                                />
                                            ) : (
                                                <Amount
                                                    minor={
                                                        grant.agreementMinor ??
                                                        0
                                                    }
                                                />
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={grant.receivedMinor}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount minor={grant.spentMinor} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={grant.recognisedMinor}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={grant.deferredMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Amount
                                                minor={grant.accruedMinor}
                                                blankZero
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
                {manage && grants.length > 0 && (
                    <PanelBody className="border-t">
                        <Form
                            {...recognise.form()}
                            className="flex flex-wrap items-end gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <Field
                                        id="as_of"
                                        label="Recognise grant income up to"
                                        error={errors.as_of}
                                        hint="Earns what was spent on each grant to that day, and posts one journal. Running it again for the same day changes nothing."
                                    >
                                        <Input
                                            id="as_of"
                                            name="as_of"
                                            type="date"
                                            defaultValue={today}
                                            required
                                        />
                                    </Field>
                                    <Button type="submit" disabled={processing}>
                                        Recognise income
                                    </Button>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                )}
            </Panel>

            {manage && enabled && (
                <div className="grid gap-3 lg:grid-cols-3">
                    <Panel className="lg:col-span-2">
                        <PanelHeader title="New grant" />
                        <PanelBody>
                            {donors.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    Add the donor first.
                                </p>
                            ) : (
                                <Form
                                    {...store.form()}
                                    className="grid gap-3 sm:grid-cols-2"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <Field
                                                id="donor_id"
                                                label="Donor"
                                                error={errors.donor_id}
                                            >
                                                <Select
                                                    id="donor_id"
                                                    name="donor_id"
                                                    required
                                                    defaultValue=""
                                                >
                                                    <option value="">
                                                        Choose a donor…
                                                    </option>
                                                    {donors.map((donor) => (
                                                        <option
                                                            key={donor.id}
                                                            value={donor.id}
                                                        >
                                                            {donor.name}
                                                        </option>
                                                    ))}
                                                </Select>
                                            </Field>
                                            <Field
                                                id="code"
                                                label="Code"
                                                error={errors.code}
                                                hint="Also the grant's code on entries."
                                            >
                                                <Input
                                                    id="code"
                                                    name="code"
                                                    required
                                                    maxLength={32}
                                                />
                                            </Field>
                                            <Field
                                                id="title"
                                                label="Title"
                                                error={errors.title}
                                                className="sm:col-span-2"
                                            >
                                                <Input
                                                    id="title"
                                                    name="title"
                                                    required
                                                    maxLength={120}
                                                />
                                            </Field>
                                            {currencies.length > 0 && (
                                                <Field
                                                    id="currency"
                                                    label="Currency"
                                                    error={errors.currency}
                                                    hint="The donor's currency: the agreement, schedule and donor report are in it."
                                                >
                                                    <Select
                                                        id="currency"
                                                        name="currency"
                                                        value={currency}
                                                        onChange={(event) =>
                                                            setCurrency(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                    >
                                                        <option value="">
                                                            {books} (the books')
                                                        </option>
                                                        {currencies.map(
                                                            (option) => (
                                                                <option
                                                                    key={
                                                                        option.code
                                                                    }
                                                                    value={
                                                                        option.code
                                                                    }
                                                                >
                                                                    {
                                                                        option.code
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </Select>
                                                </Field>
                                            )}
                                            <Field
                                                id="agreement"
                                                label={
                                                    currency
                                                        ? `Agreed amount in ${currency}`
                                                        : 'Agreed amount'
                                                }
                                                error={errors.agreement}
                                            >
                                                <Input
                                                    id="agreement"
                                                    name="agreement"
                                                    type="number"
                                                    min="0"
                                                    step={step}
                                                    required
                                                />
                                            </Field>
                                            <Field
                                                id="recognition"
                                                label="Income is earned"
                                                error={errors.recognition}
                                            >
                                                <Select
                                                    id="recognition"
                                                    name="recognition"
                                                    defaultValue="on_spending"
                                                >
                                                    {Object.entries(
                                                        RECOGNITION,
                                                    ).map(([value, label]) => (
                                                        <option
                                                            key={value}
                                                            value={value}
                                                        >
                                                            {label}
                                                        </option>
                                                    ))}
                                                </Select>
                                            </Field>
                                            <Field
                                                id="starts_on"
                                                label="Starts"
                                                error={errors.starts_on}
                                            >
                                                <Input
                                                    id="starts_on"
                                                    name="starts_on"
                                                    type="date"
                                                />
                                            </Field>
                                            <Field
                                                id="ends_on"
                                                label="Ends"
                                                error={errors.ends_on}
                                            >
                                                <Input
                                                    id="ends_on"
                                                    name="ends_on"
                                                    type="date"
                                                />
                                            </Field>
                                            <div>
                                                <Button
                                                    type="submit"
                                                    disabled={processing}
                                                >
                                                    Add grant
                                                </Button>
                                            </div>
                                        </>
                                    )}
                                </Form>
                            )}
                        </PanelBody>
                    </Panel>
                    <Panel>
                        <PanelHeader title="New donor" />
                        <PanelBody>
                            <Form
                                {...storeDonor.form()}
                                resetOnSuccess
                                className="grid gap-3"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <Field
                                            id="donor-name"
                                            label="Name"
                                            error={errors.name}
                                        >
                                            <Input
                                                id="donor-name"
                                                name="name"
                                                required
                                                maxLength={160}
                                            />
                                        </Field>
                                        <Field
                                            id="donor-email"
                                            label="Email"
                                            error={errors.email}
                                        >
                                            <Input
                                                id="donor-email"
                                                name="email"
                                                type="email"
                                            />
                                        </Field>
                                        <div>
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                Add donor
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </PanelBody>
                    </Panel>
                </div>
            )}
        </>
    );
}
