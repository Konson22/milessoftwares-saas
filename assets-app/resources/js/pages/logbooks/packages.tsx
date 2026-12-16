import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Check, SelectField, TextField } from '@/components/fields';
import type { DepartmentOption } from '@/components/logbook-form';
import { LogbookIcon } from '@/components/logbook-icon';
import { PageHeader } from '@/components/page-header';
import { install } from '@/routes/packages';

type Package = {
    key: string;
    name: string;
    description: string;
    icon: string;
    sheets: {
        name: string;
        code: string;
        fields: number;
        schedule: string | null;
        assign: 'custodian' | 'operator' | null;
    }[];
};

const ASSIGN = {
    custodian: 'to its assets’ custodians',
    operator: 'to its assets’ operators',
};

/**
 * ADR-0037 A8: a ready logbook in one step: its log sheets from the
 * starters, schedules and assignments. Everything stays changeable.
 */
export default function Packages({
    packages,
    departments,
    canFileUnderWorkspace,
}: {
    packages: Package[];
    departments: DepartmentOption[];
    canFileUnderWorkspace: boolean;
}) {
    const [open, setOpen] = useState<string | null>(null);

    return (
        <>
            <Head title="Logsheet packages" />
            <PageHeader
                title="Logsheet packages"
                description="A logsheet with its log sheets, schedules and assignments, ready to use. Change or archive any part afterwards."
            />
            <div className="grid gap-4 lg:grid-cols-2">
                {packages.map((p) => (
                    <Panel key={p.key}>
                        <PanelHeader
                            title={
                                <span className="flex items-center gap-2">
                                    <LogbookIcon icon={p.icon} />
                                    {p.name}
                                </span>
                            }
                            description={p.description}
                        />
                        <PanelBody className="grid gap-3">
                            <ul className="grid gap-1 text-sm">
                                {p.sheets.map((s) => (
                                    <li key={s.code}>
                                        <span className="font-medium">
                                            {s.name}
                                        </span>{' '}
                                        <span className="text-muted-foreground">
                                            · {s.code} · {s.fields} fields
                                            {s.schedule
                                                ? ` · ${s.schedule}`
                                                : ''}
                                            {s.assign
                                                ? ` · assigned ${ASSIGN[s.assign]}`
                                                : ''}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                            {open === p.key ? (
                                <InstallForm
                                    pkg={p}
                                    departments={departments}
                                    canFileUnderWorkspace={
                                        canFileUnderWorkspace
                                    }
                                    onCancel={() => setOpen(null)}
                                />
                            ) : (
                                <div>
                                    <Button onClick={() => setOpen(p.key)}>
                                        Install
                                    </Button>
                                </div>
                            )}
                        </PanelBody>
                    </Panel>
                ))}
            </div>
        </>
    );
}

function InstallForm({
    pkg,
    departments,
    canFileUnderWorkspace,
    onCancel,
}: {
    pkg: Package;
    departments: DepartmentOption[];
    canFileUnderWorkspace: boolean;
    onCancel: () => void;
}) {
    const errors = usePage().props.errors as Record<string, string>;
    const [busy, setBusy] = useState(false);
    const [data, setData] = useState({
        name: pkg.name,
        department_id:
            !canFileUnderWorkspace && departments.length === 1
                ? departments[0].id
                : '',
        restricted: false,
        publish: true,
    });
    const set = (patch: Partial<typeof data>) => setData({ ...data, ...patch });

    return (
        <form
            className="grid gap-3 border-t pt-3"
            onSubmit={(e) => {
                e.preventDefault();
                setBusy(true);
                router.post(
                    install().url,
                    {
                        package: pkg.key,
                        ...data,
                        department_id: data.department_id || null,
                    },
                    { onFinish: () => setBusy(false) },
                );
            }}
        >
            <TextField
                label="Logsheet name"
                value={data.name}
                onChange={(name) => set({ name })}
                error={errors.name}
            />
            <SelectField
                label="Department"
                value={data.department_id}
                onChange={(department_id) => set({ department_id })}
                options={departments.map((d) => ({
                    value: d.id,
                    label: d.name,
                }))}
                empty={
                    canFileUnderWorkspace
                        ? 'The whole workspace'
                        : 'Choose a department'
                }
                error={errors.department_id}
                hint="With a department, its sheets are also assigned to it."
            />
            <Check
                label="Restricted: only people given access reach it"
                checked={data.restricted}
                onChange={(restricted) => set({ restricted })}
            />
            <Check
                label="Publish the log sheets now, with their schedules"
                checked={data.publish}
                onChange={(publish) => set({ publish })}
            />
            {!data.publish && (
                <p className="text-xs text-muted-foreground">
                    Left as drafts: review each template, publish it, then set
                    up its schedule.
                </p>
            )}
            {errors.package && (
                <p className="text-sm text-destructive">{errors.package}</p>
            )}
            <div className="flex gap-2">
                <Button type="submit" disabled={busy}>
                    Install {pkg.name}
                </Button>
                <Button type="button" variant="ghost" onClick={onCancel}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}
