import { Head, useForm } from '@inertiajs/react';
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

type Item = {
    id: number;
    name: string;
    code: string;
    description: string | null;
    countable: boolean;
    isActive: boolean;
    halls: number;
    total: number;
};

export default function Equipment({ items }: { items: Item[] }) {
    return (
        <>
            <Head title="Equipment" />
            <PageHeader
                title="Equipment and facilities"
                actions={
                    <ModalButton
                        label="Add equipment"
                        size="default"
                        maxWidth="md"
                    >
                        {(close) => <EquipmentForm close={close} />}
                    </ModalButton>
                }
            />
            <Panel>
                <DataTable>
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Code</th>
                            <th>Kind</th>
                            <th className="text-right">Halls</th>
                            <th className="text-right">Units</th>
                            <th>Status</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((e) => (
                            <tr key={e.id}>
                                <td>
                                    {e.name}
                                    {e.description && (
                                        <p className="text-xs text-muted-foreground">
                                            {e.description}
                                        </p>
                                    )}
                                </td>
                                <td>{e.code}</td>
                                <td>
                                    {e.countable ? 'Countable' : 'Facility'}
                                </td>
                                <td className="text-right tabular-nums">
                                    {e.halls}
                                </td>
                                <td className="text-right tabular-nums">
                                    {e.countable ? e.total : '—'}
                                </td>
                                <td>{e.isActive ? 'Active' : 'Retired'}</td>
                                <td className="text-right">
                                    <ModalButton
                                        label="Edit"
                                        variant="outline"
                                        maxWidth="md"
                                        title={`Edit ${e.name}`}
                                    >
                                        {(close) => (
                                            <EquipmentForm
                                                item={e}
                                                close={close}
                                            />
                                        )}
                                    </ModalButton>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </DataTable>
            </Panel>
        </>
    );
}

function EquipmentForm({ item, close }: { item?: Item; close: () => void }) {
    const form = useForm({
        name: item?.name ?? '',
        code: item?.code ?? '',
        description: item?.description ?? '',
        countable: item?.countable ?? false,
        is_active: item?.isActive ?? true,
    });

    return (
        <form
            className="grid gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                const options = { preserveScroll: true, onSuccess: close };
                if (item) {
                    form.put(appUrl(`/equipment/${item.id}`), options);
                } else {
                    form.post(appUrl('/equipment'), options);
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
                    onChange={(e) => form.setData('code', e.target.value)}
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
                label="Countable (e.g. microphones): halls hold a quantity"
                checked={form.data.countable}
                onChange={(e) => form.setData('countable', e.target.checked)}
            />
            <Checkbox
                label="Active (offered in halls and booking forms)"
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
