import { Form, Head, Link, usePage } from '@inertiajs/react';
import { ListTree, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Amount } from '@/components/amount';
import { EmptyState } from '@miles/ui/components/empty-state';
import { Field, Select } from '@/components/field';
import { PageHeader } from '@miles/ui/components/page-header';
import {
    Panel,
    PanelBody,
    PanelHeader,
    PanelToolbar,
} from '@miles/ui/components/panel';
import { SearchField } from '@miles/ui/components/search-field';
import { StatusBadge } from '@miles/ui/components/status-badge';
import { Button } from '@miles/ui/components/ui/button';
import { Input } from '@miles/ui/components/ui/input';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { useCan } from '@/lib/access';
import { show, store, update } from '@/routes/accounts';

type Account = {
    id: string;
    code: string;
    name: string;
    type: string;
    bankKind: string | null;
    bankName: string | null;
    bankAccountNumber: string | null;
    currency: string | null;
    description: string | null;
    cashFlow: string | null;
    cashFlowLabel: string | null;
    costNature: string | null;
    /** Dimensions lines on it must name (cost_centre, project, ...). */
    requires: string[];
    system: boolean;
    active: boolean;
    balanceMinor: number;
};

type Option = { value: string; label: string };

type Props = {
    accounts: Account[];
    types: Option[];
    bankKinds: Option[];
    cashFlows: Option[];
    dimensionKinds: { kind: string; label: string }[];
};

const TYPE_TONES: Record<
    string,
    'info' | 'warning' | 'success' | 'danger' | 'neutral'
> = {
    asset: 'info',
    liability: 'warning',
    equity: 'neutral',
    revenue: 'success',
    expense: 'danger',
};

function AccountFields({
    account,
    types,
    bankKinds,
    cashFlows,
    dimensionKinds,
    errors,
}: {
    account?: Account;
    types: Option[];
    bankKinds: Option[];
    cashFlows: Option[];
    dimensionKinds: { kind: string; label: string }[];
    errors: Record<string, string>;
}) {
    const id = account?.id ?? 'new';
    const [type, setType] = useState(account?.type ?? 'expense');
    const [bankKind, setBankKind] = useState(account?.bankKind ?? '');
    const { currency: books, multicurrency } = usePage().props;

    return (
        <>
            <Field id={`${id}-code`} label="Code" error={errors.code}>
                <Input
                    id={`${id}-code`}
                    name="code"
                    defaultValue={account?.code}
                    required
                    maxLength={16}
                />
            </Field>
            <Field
                id={`${id}-name`}
                label="Name"
                error={errors.name}
                className="sm:col-span-2"
            >
                <Input
                    id={`${id}-name`}
                    name="name"
                    defaultValue={account?.name}
                    required
                />
            </Field>
            <Field id={`${id}-type`} label="Type" error={errors.type}>
                <Select
                    id={`${id}-type`}
                    name="type"
                    value={type}
                    onChange={(event) => {
                        setType(event.target.value);
                        if (event.target.value !== 'asset') {
                            setBankKind('');
                        }
                    }}
                    disabled={account?.system}
                >
                    {types.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
                {account?.system && (
                    <input type="hidden" name="type" value={type} />
                )}
            </Field>
            {type === 'asset' && (
                <Field
                    id={`${id}-bank-kind`}
                    label="Holds money"
                    error={errors.bank_kind}
                >
                    <Select
                        id={`${id}-bank-kind`}
                        name="bank_kind"
                        value={bankKind}
                        onChange={(event) => setBankKind(event.target.value)}
                        disabled={account?.system}
                    >
                        <option value="">No</option>
                        {bankKinds.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </Select>
                    {account?.system && (
                        <input
                            type="hidden"
                            name="bank_kind"
                            value={bankKind}
                        />
                    )}
                </Field>
            )}
            {bankKind !== '' && (
                <>
                    <Field
                        id={`${id}-bank-name`}
                        label="Bank or provider"
                        error={errors.bank_name}
                    >
                        <Input
                            id={`${id}-bank-name`}
                            name="bank_name"
                            defaultValue={account?.bankName ?? ''}
                        />
                    </Field>
                    <Field
                        id={`${id}-bank-number`}
                        label="Account number"
                        error={errors.bank_account_number}
                    >
                        <Input
                            id={`${id}-bank-number`}
                            name="bank_account_number"
                            defaultValue={account?.bankAccountNumber ?? ''}
                        />
                    </Field>
                    {multicurrency && (
                        <Field
                            id={`${id}-currency`}
                            label="Currency"
                            error={errors.currency}
                            hint={`Blank for ${books ?? 'the books’ currency'}. Fixed once posted to.`}
                        >
                            <Input
                                id={`${id}-currency`}
                                name="currency"
                                maxLength={3}
                                placeholder={books ?? ''}
                                className="uppercase"
                                defaultValue={account?.currency ?? ''}
                            />
                        </Field>
                    )}
                </>
            )}
            {['asset', 'liability', 'equity'].includes(type) &&
                bankKind === '' && (
                    <Field
                        id={`${id}-cash-flow`}
                        label="In the cash flow under"
                        error={errors.cash_flow}
                    >
                        <Select
                            id={`${id}-cash-flow`}
                            name="cash_flow"
                            defaultValue={account?.cashFlow ?? ''}
                        >
                            <option value="">Automatic</option>
                            {cashFlows.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                )}
            {type === 'expense' && (
                <Field
                    id={`${id}-cost-nature`}
                    label="Cost is"
                    error={errors.cost_nature}
                >
                    <Select
                        id={`${id}-cost-nature`}
                        name="cost_nature"
                        defaultValue={account?.costNature ?? ''}
                    >
                        <option value="">Not classified</option>
                        <option value="direct">Direct (programme)</option>
                        <option value="indirect">Indirect (overhead)</option>
                    </Select>
                </Field>
            )}
            <Field
                id={`${id}-description`}
                label="Description"
                error={errors.description}
                className="sm:col-span-2"
            >
                <Input
                    id={`${id}-description`}
                    name="description"
                    defaultValue={account?.description ?? ''}
                />
            </Field>
            <fieldset className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm sm:col-span-4">
                <legend className="sr-only">Required on lines</legend>
                <span className="text-muted-foreground">
                    Lines entered by hand need:
                </span>
                {dimensionKinds.map((dimension) => (
                    <label
                        key={dimension.kind}
                        className="flex items-center gap-2"
                    >
                        <input
                            type="hidden"
                            name={`requires_${dimension.kind}`}
                            value="0"
                        />
                        <input
                            type="checkbox"
                            name={`requires_${dimension.kind}`}
                            value="1"
                            defaultChecked={
                                account?.requires.includes(dimension.kind) ??
                                false
                            }
                        />
                        {dimension.label.toLowerCase()}
                    </label>
                ))}
            </fieldset>
        </>
    );
}

/**
 * The chart of accounts, by type, with balances.
 */
export default function Accounts({
    accounts,
    types,
    bankKinds,
    cashFlows,
    dimensionKinds,
}: Props) {
    const can = useCan();
    const canManage = can('finance.accounts.manage');
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [type, setType] = useState('');

    const shown = useMemo(() => {
        const term = search.trim().toLowerCase();

        return accounts.filter(
            (account) =>
                (type === '' || account.type === type) &&
                (term === '' ||
                    `${account.code} ${account.name}`
                        .toLowerCase()
                        .includes(term)),
        );
    }, [accounts, search, type]);

    const columns = useMemo<DataTableColumn<Account>[]>(
        () => [
            {
                accessorKey: 'code',
                header: 'Code',
                cell: ({ row }) => (
                    <span className="font-mono text-xs">
                        {row.original.code}
                    </span>
                ),
            },
            {
                accessorKey: 'name',
                header: 'Name',
                cell: ({ row }) => (
                    <>
                        <Link
                            href={show(row.original.id)}
                            className="font-medium hover:underline"
                        >
                            {row.original.name}
                        </Link>
                        {row.original.description && (
                            <span className="block text-xs text-muted-foreground">
                                {row.original.description}
                            </span>
                        )}
                    </>
                ),
            },
            {
                accessorKey: 'type',
                header: 'Type',
                cell: ({ row }) => (
                    <StatusBadge tone={TYPE_TONES[row.original.type]}>
                        {
                            types.find(
                                (option) => option.value === row.original.type,
                            )?.label
                        }
                    </StatusBadge>
                ),
            },
            {
                id: 'flags',
                header: 'Flags',
                enableSorting: false,
                cell: ({ row }) => {
                    const account = row.original;

                    return (
                        <span className="space-x-1">
                            {account.system && (
                                <StatusBadge>System</StatusBadge>
                            )}
                            {account.bankKind && (
                                <StatusBadge tone="info">
                                    {
                                        bankKinds.find(
                                            (option) =>
                                                option.value ===
                                                account.bankKind,
                                        )?.label
                                    }
                                </StatusBadge>
                            )}
                            {account.currency && (
                                <StatusBadge tone="info">
                                    {account.currency}
                                </StatusBadge>
                            )}
                            {!account.active && (
                                <StatusBadge tone="warning">Closed</StatusBadge>
                            )}
                        </span>
                    );
                },
            },
            {
                accessorKey: 'balanceMinor',
                header: 'Balance',
                meta: { align: 'right' },
                cell: ({ row }) => <Amount minor={row.original.balanceMinor} />,
            },
            ...(canManage
                ? [
                      {
                          id: 'edit',
                          header: '',
                          enableSorting: false,
                          meta: { align: 'right' as const },
                          cell: ({ row }) => (
                              <Button
                                  variant="ghost"
                                  size="sm"
                                  onClick={() => setEditing(row.original.id)}
                              >
                                  Edit
                              </Button>
                          ),
                      } satisfies DataTableColumn<Account>,
                  ]
                : []),
        ],
        [types, bankKinds, canManage],
    );

    return (
        <>
            <Head title="Chart of accounts" />
            <PageHeader
                title="Chart of accounts"
                description="Every account the books use. Accounts marked System are posted to automatically."
                actions={
                    canManage && (
                        <Button onClick={() => setAdding((value) => !value)}>
                            <Plus className="size-4" aria-hidden />
                            New account
                        </Button>
                    )
                }
            />

            {adding && (
                <Panel className="mb-3">
                    <PanelHeader title="New account" />
                    <PanelBody>
                        <Form
                            {...store.form()}
                            onSuccess={() => setAdding(false)}
                            className="grid gap-3 sm:grid-cols-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <AccountFields
                                        types={types}
                                        bankKinds={bankKinds}
                                        cashFlows={cashFlows}
                                        dimensionKinds={dimensionKinds}
                                        errors={errors}
                                    />
                                    <div className="flex gap-2 sm:col-span-4">
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Add account
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            onClick={() => setAdding(false)}
                                        >
                                            Cancel
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </PanelBody>
                </Panel>
            )}

            <Panel>
                <PanelToolbar>
                    <SearchField
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search code or name"
                        aria-label="Search accounts"
                    />
                    <Select
                        value={type}
                        onChange={(event) => setType(event.target.value)}
                        aria-label="Account type"
                        className="w-44"
                    >
                        <option value="">All types</option>
                        {types.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </Select>
                </PanelToolbar>
                {accounts.length === 0 ? (
                    <EmptyState icon={ListTree} title="No accounts yet" />
                ) : (
                    <DataTable
                        columns={columns}
                        data={shown}
                        empty="No account matches."
                        pageSize={50}
                        getRowId={(account) => account.id}
                        rowOverride={(account) =>
                            editing === account.id ? (
                                <Form
                                    {...update.form(account.id)}
                                    onSuccess={() => setEditing(null)}
                                    className="grid gap-3 sm:grid-cols-4"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <AccountFields
                                                account={account}
                                                types={types}
                                                bankKinds={bankKinds}
                                                cashFlows={cashFlows}
                                                dimensionKinds={dimensionKinds}
                                                errors={errors}
                                            />
                                            {!account.system && (
                                                <label className="flex items-center gap-2 self-end pb-2 text-sm">
                                                    <input
                                                        type="hidden"
                                                        name="active"
                                                        value="0"
                                                    />
                                                    <input
                                                        type="checkbox"
                                                        name="active"
                                                        value="1"
                                                        defaultChecked={
                                                            account.active
                                                        }
                                                    />
                                                    Open for posting
                                                </label>
                                            )}
                                            {errors.active && (
                                                <p className="text-sm text-destructive sm:col-span-4">
                                                    {errors.active}
                                                </p>
                                            )}
                                            <div className="flex gap-2 sm:col-span-4">
                                                <Button
                                                    type="submit"
                                                    disabled={processing}
                                                >
                                                    Save
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setEditing(null)
                                                    }
                                                >
                                                    Cancel
                                                </Button>
                                            </div>
                                        </>
                                    )}
                                </Form>
                            ) : null
                        }
                    />
                )}
            </Panel>
        </>
    );
}
