import { Head, Link } from '@inertiajs/react';
import { History } from 'lucide-react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { Changes } from '@/components/changes';
import { FilterBar, FilterField } from '@/components/filters';
import { DataTable, Pagination, Select, TextInput } from '@/components/ui';
import { humanAction } from '@/lib/format';
import type { Option, Paginated } from '@/types';
import { appUrl } from '@/lib/url';

type Log = {
    id: number;
    action: string;
    type: string | null;
    entityId: number | null;
    label: string | null;
    user: string;
    old: Record<string, unknown> | null;
    new: Record<string, unknown> | null;
    ip: string | null;
    at: string;
};

type Props = {
    logs: Paginated<Log>;
    filters: Record<string, string | undefined>;
    types: string[];
    actions: string[];
    users: Option[];
};

export default function Audit({ logs, filters, types, actions, users }: Props) {
    return (
        <>
            <Head title="Audit trail" />
            <PageHeader
                title="Audit trail"
                badges={
                    <span className="text-sm text-muted-foreground">
                        Read-only: records cannot be edited or deleted
                    </span>
                }
            />
            <Panel>
                <FilterBar
                    url={appUrl('/audit')}
                    initial={{
                        q: filters.q ?? '',
                        type: filters.type ?? '',
                        action: filters.action ?? '',
                        user: filters.user ?? '',
                        from: filters.from ?? '',
                        to: filters.to ?? '',
                        entity: filters.entity ?? '',
                    }}
                >
                    {(v, set) => (
                        <>
                            <FilterField
                                label="Search"
                                className="min-w-40 flex-1"
                            >
                                <TextInput
                                    placeholder="Record or person"
                                    value={v.q}
                                    onChange={(e) => set('q', e.target.value)}
                                />
                            </FilterField>
                            <FilterField label="Record type">
                                <Select
                                    value={v.type}
                                    onChange={(e) =>
                                        set('type', e.target.value)
                                    }
                                >
                                    <option value="">Any</option>
                                    {types.map((t) => (
                                        <option key={t} value={t}>
                                            {t}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="Action">
                                <Select
                                    value={v.action}
                                    onChange={(e) =>
                                        set('action', e.target.value)
                                    }
                                    className="w-48"
                                >
                                    <option value="">Any</option>
                                    {actions.map((a) => (
                                        <option key={a} value={a}>
                                            {humanAction(a)}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="By">
                                <Select
                                    value={v.user}
                                    onChange={(e) =>
                                        set('user', e.target.value)
                                    }
                                    className="w-44"
                                >
                                    <option value="">Anyone</option>
                                    {users.map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name}
                                        </option>
                                    ))}
                                </Select>
                            </FilterField>
                            <FilterField label="From">
                                <TextInput
                                    type="date"
                                    value={v.from}
                                    onChange={(e) =>
                                        set('from', e.target.value)
                                    }
                                />
                            </FilterField>
                            <FilterField label="To">
                                <TextInput
                                    type="date"
                                    value={v.to}
                                    onChange={(e) => set('to', e.target.value)}
                                />
                            </FilterField>
                        </>
                    )}
                </FilterBar>
                {logs.data.length === 0 ? (
                    <EmptyState icon={History} title="No audit records match" />
                ) : (
                    <DataTable>
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Who</th>
                                <th>Action</th>
                                <th>Record</th>
                                <th>Changes</th>
                                <th>IP address</th>
                            </tr>
                        </thead>
                        <tbody>
                            {logs.data.map((l) => (
                                <tr key={l.id}>
                                    <td className="whitespace-nowrap">
                                        {l.at}
                                    </td>
                                    <td className="whitespace-nowrap">
                                        {l.user}
                                    </td>
                                    <td className="whitespace-nowrap">
                                        {humanAction(l.action)}
                                    </td>
                                    <td>
                                        {l.type === 'booking' && l.entityId ? (
                                            <Link
                                                href={appUrl(
                                                    `/bookings/${l.entityId}`,
                                                )}
                                                className="text-primary hover:underline"
                                            >
                                                {l.label}
                                            </Link>
                                        ) : (
                                            l.label
                                        )}
                                        {l.type && (
                                            <p className="text-xs text-muted-foreground">
                                                {l.type}
                                                {l.entityId
                                                    ? ` #${l.entityId}`
                                                    : ''}
                                            </p>
                                        )}
                                    </td>
                                    <td className="max-w-md text-xs">
                                        <Changes old={l.old} next={l.new} />
                                    </td>
                                    <td className="text-xs whitespace-nowrap">
                                        {l.ip}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </DataTable>
                )}
                <Pagination page={logs} />
            </Panel>
        </>
    );
}
