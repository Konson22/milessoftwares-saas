import { Head, Link, useForm } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { ModalButton } from '@/components/dialogs';
import {
    Checkbox,
    DataTable,
    Field,
    TextArea,
    TextInput,
} from '@/components/ui';
import { appUrl } from '@/lib/url';

type Dept = {
    id: number;
    name: string;
    code: string;
    description: string | null;
    isActive: boolean;
    users: number;
    bookings: number;
    held: number;
    cancelled: number;
    hours: number;
};

export default function Departments({
    departments,
    canManage,
}: {
    departments: Dept[];
    canManage: boolean;
}) {
    return (
        <>
            <Head title="Departments" />
            <PageHeader
                title="Departments and units"
                actions={
                    canManage && (
                        <ModalButton
                            label="Add department"
                            size="default"
                            maxWidth="md"
                        >
                            {(close) => <DepartmentForm close={close} />}
                        </ModalButton>
                    )
                }
            />
            <Panel>
                <DataTable>
                    <thead>
                        <tr>
                            <th>Department</th>
                            <th>Code</th>
                            <th className="text-right">People</th>
                            <th className="text-right">Bookings</th>
                            <th className="text-right">Held</th>
                            <th className="text-right">Cancelled</th>
                            <th className="text-right">Hours used</th>
                            <th>Status</th>
                            {canManage && <th />}
                        </tr>
                    </thead>
                    <tbody>
                        {departments.map((d) => (
                            <tr key={d.id}>
                                <td>
                                    <Link
                                        href={appUrl(`/departments/${d.id}`)}
                                        className="font-medium text-primary hover:underline"
                                    >
                                        {d.name}
                                    </Link>
                                    {d.description && (
                                        <p className="text-xs text-muted-foreground">
                                            {d.description}
                                        </p>
                                    )}
                                </td>
                                <td>{d.code}</td>
                                <td className="text-right tabular-nums">
                                    {d.users}
                                </td>
                                <td className="text-right tabular-nums">
                                    {d.bookings}
                                </td>
                                <td className="text-right tabular-nums">
                                    {d.held}
                                </td>
                                <td className="text-right tabular-nums">
                                    {d.cancelled}
                                </td>
                                <td className="text-right tabular-nums">
                                    {d.hours}
                                </td>
                                <td>{d.isActive ? 'Active' : 'Inactive'}</td>
                                {canManage && (
                                    <td className="text-right">
                                        <ModalButton
                                            label="Edit"
                                            variant="outline"
                                            maxWidth="md"
                                            title={`Edit ${d.name}`}
                                        >
                                            {(close) => (
                                                <DepartmentForm
                                                    item={d}
                                                    close={close}
                                                />
                                            )}
                                        </ModalButton>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </DataTable>
            </Panel>
        </>
    );
}

function DepartmentForm({ item, close }: { item?: Dept; close: () => void }) {
    const form = useForm({
        name: item?.name ?? '',
        code: item?.code ?? '',
        description: item?.description ?? '',
        is_active: item?.isActive ?? true,
    });
    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                const options = { preserveScroll: true, onSuccess: close };
                if (item) {
                    form.put(appUrl(`/departments/${item.id}`), options);
                } else {
                    form.post(appUrl('/departments'), options);
                }
            }}
        >
            <Field label="Name" required error={form.errors.name}>
                <TextInput
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                    required
                />
            </Field>
            <Field label="Code" required error={form.errors.code}>
                <TextInput
                    value={form.data.code}
                    onChange={(e) =>
                        form.setData('code', e.target.value.toUpperCase())
                    }
                    required
                />
            </Field>
            <Field label="Description" error={form.errors.description}>
                <TextArea
                    value={form.data.description}
                    onChange={(e) =>
                        form.setData('description', e.target.value)
                    }
                />
            </Field>
            <Checkbox
                label="Active"
                checked={form.data.is_active}
                onChange={(e) => form.setData('is_active', e.target.checked)}
            />
            <div className="flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={close}>
                    Cancel
                </Button>
                <Button type="submit" disabled={form.processing}>
                    Save
                </Button>
            </div>
        </form>
    );
}
