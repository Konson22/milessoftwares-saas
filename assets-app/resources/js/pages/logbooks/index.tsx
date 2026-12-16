import { Head, Link, router } from '@inertiajs/react';
import { BookOpen, Building2, Plus } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@miles/ui/components/empty-state';
import { PageHeader } from '@/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { LogbookForm, type DepartmentOption } from '@/components/logbook-form';
import { LogbookIcon } from '@/components/logbook-icon';
import { SelectField } from '@/components/fields';
import { index, show, store } from '@/routes/logbooks';
import { index as packagesIndex } from '@/routes/packages';
import { starters } from '@/routes/sheets';

type Props = {
    archived: boolean;
    logbooks: {
        id: string;
        name: string;
        description: string | null;
        icon: string | null;
        restricted: boolean;
        status: string;
        department: string | null;
        category: string | null;
        sheets: number;
        entries: number;
    }[];
    canManage: boolean;
    departments: DepartmentOption[];
    canFileUnderWorkspace: boolean;
    categories: { value: string; label: string }[];
    category: string | null;
};

export default function Logbooks({
    archived,
    logbooks,
    canManage,
    departments,
    canFileUnderWorkspace,
    categories,
    category,
}: Props) {
    const [creating, setCreating] = useState(false);
    const [newSheet, setNewSheet] = useState(false);
    const [sheetLogbook, setSheetLogbook] = useState('');

    return (
        <>
            <Head title="Logsheets" />
            <PageHeader
                title={archived ? 'Archived logsheets' : 'Logsheets'}
                description="Logsheets for facilities, fleet and field operations, each with its log sheets."
                actions={
                    <>
                        <Button asChild variant="ghost">
                            <Link
                                href={index({
                                    query: archived ? {} : { archived: 1 },
                                })}
                            >
                                {archived ? 'Active logsheets' : 'Archived'}
                            </Link>
                        </Button>
                        {canManage && !archived && logbooks.length > 0 && (
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setNewSheet(!newSheet);
                                    setCreating(false);
                                }}
                            >
                                <Plus /> New log sheet
                            </Button>
                        )}
                        {canManage && !archived && (
                            <Button asChild variant="outline">
                                <Link href={packagesIndex()}>
                                    Install a package
                                </Link>
                            </Button>
                        )}
                        {canManage && !archived && (
                            <Button
                                onClick={() => {
                                    setCreating(!creating);
                                    setNewSheet(false);
                                }}
                            >
                                <Plus /> New logsheet
                            </Button>
                        )}
                    </>
                }
            />

            {newSheet && (
                <Panel className="mb-6">
                    <PanelHeader title="New log sheet" />
                    <PanelBody>
                        <form
                            className="flex flex-wrap items-end gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                if (sheetLogbook !== '') {
                                    router.visit(starters(sheetLogbook).url);
                                }
                            }}
                        >
                            <SelectField
                                label="In which logsheet"
                                value={sheetLogbook}
                                onChange={setSheetLogbook}
                                options={logbooks.map((l) => ({
                                    value: l.id,
                                    label: l.name,
                                }))}
                                empty="Choose a logsheet"
                                className="w-80"
                            />
                            <Button
                                type="submit"
                                disabled={sheetLogbook === ''}
                            >
                                Continue
                            </Button>
                        </form>
                        <p className="mt-2 text-sm text-muted-foreground">
                            Next you start from a ready-made template
                            (generator, vehicle, temperature, inspection…) or a
                            blank sheet. Inside a logsheet, use its New log sheet
                            button.
                        </p>
                    </PanelBody>
                </Panel>
            )}

            {creating && (
                <Panel className="mb-6">
                    <PanelHeader title="New logsheet" />
                    <PanelBody>
                        <LogbookForm
                            initial={{
                                name: '',
                                description: null,
                                icon: 'book',
                                restricted: false,
                                departmentId: null,
                            }}
                            departments={departments}
                            canFileUnderWorkspace={canFileUnderWorkspace}
                            categories={categories}
                            url={store().url}
                            method="post"
                            submitLabel="Create logsheet"
                        />
                    </PanelBody>
                </Panel>
            )}

            {categories.length > 0 && (
                <div className="mb-4 max-w-xs">
                    <SelectField
                        label="Category"
                        value={category ?? ''}
                        onChange={(c) =>
                            router.get(
                                index().url,
                                {
                                    category: c || undefined,
                                    archived: archived ? 1 : undefined,
                                },
                                { preserveState: true },
                            )
                        }
                        options={categories}
                        empty="Every category"
                    />
                </div>
            )}

            {logbooks.length === 0 ? (
                <Panel>
                    <EmptyState
                        icon={BookOpen}
                        title={
                            archived
                                ? 'No archived logsheets'
                                : 'No logsheets yet'
                        }
                        action={
                            canManage &&
                            !archived && (
                                <Button onClick={() => setCreating(true)}>
                                    <Plus /> Create the first logsheet
                                </Button>
                            )
                        }
                    >
                        {canManage
                            ? 'Create a logsheet, then add log sheets from a starter template or from scratch.'
                            : 'Logsheets you can reach appear here.'}
                    </EmptyState>
                </Panel>
            ) : (
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    {logbooks.map((l) => (
                        <Link
                            key={l.id}
                            href={show(l.id)}
                            className="group flex flex-col rounded-lg border bg-card shadow-[0_1px_2px_#e3e3e3] transition-[border-color,box-shadow] hover:border-[#c9d8ff] hover:shadow-[0_2px_6px_#d6d6d6] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        >
                            <span className="flex items-start gap-3 p-4">
                                <span className="grid size-10 shrink-0 place-items-center rounded-md bg-[#e8efff] text-primary">
                                    <LogbookIcon icon={l.icon} />
                                </span>
                                <span className="grid min-w-0 flex-1 gap-1">
                                    <span className="flex items-center gap-2">
                                        <span className="truncate font-semibold group-hover:text-primary">
                                            {l.name}
                                        </span>
                                    </span>
                                    <span className="line-clamp-2 min-h-10 text-sm text-muted-foreground">
                                        {l.description ?? 'No description.'}
                                    </span>
                                </span>
                            </span>
                            <span className="mt-auto flex items-center gap-4 border-t border-[#ebebeb] bg-[#fafafa] px-4 py-2.5 text-xs text-muted-foreground">
                                <span className="inline-flex min-w-0 items-center gap-1">
                                    <Building2
                                        className="size-3 shrink-0"
                                        aria-hidden
                                    />
                                    <span className="truncate">
                                        {l.department ?? 'Whole workspace'}
                                        {l.category ? ` · ${l.category}` : ''}
                                    </span>
                                </span>
                                <span>
                                    <span className="font-semibold text-foreground tabular-nums">
                                        {l.sheets}
                                    </span>{' '}
                                    {l.sheets === 1
                                        ? 'log sheet'
                                        : 'log sheets'}
                                </span>
                                <span>
                                    <span className="font-semibold text-foreground tabular-nums">
                                        {l.entries}
                                    </span>{' '}
                                    {l.entries === 1 ? 'entry' : 'entries'}
                                </span>
                            </span>
                        </Link>
                    ))}
                </div>
            )}
        </>
    );
}
