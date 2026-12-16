import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { SelectField, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { center as centerIndex } from '@/routes/reports';
import * as center from '@/routes/reports/center';

type Option = { value: string; label: string };

type Filters = {
    from: string | null;
    to: string | null;
    status: string | null;
    search: string | null;
    branch?: string | null;
    subject?: string | null;
};

type Props = {
    reportKey: string;
    title: string;
    group: string;
    columns: Record<string, string>;
    rows: Record<string, unknown>[];
    total: number;
    page: number;
    pages: number;
    filters: Filters;
    /** ADR-0040 O5: branch filter, and the office, store or staff member a statement is about. */
    branches?: Option[];
    subject?: { kind: string; options: Option[] } | null;
    canExport: boolean;
    limit: number;
};

const FORMATS = [
    ['csv', 'CSV'],
    ['xlsx', 'Excel'],
    ['pdf', 'PDF'],
] as const;

/** One report of the reporting centre: filters, a table, print and export. */
export default function ReportShow(props: Props) {
    const { reportKey, title, group, columns, rows, total, page, pages } =
        props;
    const [f, setF] = useState({
        from: props.filters.from ?? '',
        to: props.filters.to ?? '',
        status: props.filters.status ?? '',
        search: props.filters.search ?? '',
        branch: props.filters.branch ?? '',
        subject: props.filters.subject ?? '',
    });
    const query = Object.fromEntries(
        Object.entries(f).filter(([, v]) => v !== ''),
    );
    const go = (extra: Record<string, string | number> = {}) =>
        router.get(
            center.show(reportKey).url,
            { ...query, ...extra },
            { preserveState: true },
        );
    const truncated =
        total >= props.limit
            ? ` (first ${props.limit}; narrow the filters)`
            : '';

    return (
        <>
            <Head title={title} />
            <div className="print:hidden">
                <PageHeader
                    title={title}
                    description={
                        <>
                            <Link
                                href={centerIndex().url}
                                className="hover:underline"
                            >
                                Reporting centre
                            </Link>
                            {` · ${group} · ${total} row(s)${truncated}`}
                        </>
                    }
                    actions={
                        <div className="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                onClick={() => window.print()}
                            >
                                Print
                            </Button>
                            {props.canExport &&
                                FORMATS.map(([format, label]) => (
                                    <Button
                                        key={format}
                                        variant="outline"
                                        asChild
                                    >
                                        <a
                                            href={
                                                center.exportMethod(
                                                    {
                                                        report: reportKey,
                                                        format,
                                                    },
                                                    { query },
                                                ).url
                                            }
                                        >
                                            {label}
                                        </a>
                                    </Button>
                                ))}
                        </div>
                    }
                />
                <Panel>
                    <PanelBody>
                        <form
                            className="grid gap-3 sm:grid-cols-3 lg:grid-cols-4"
                            onSubmit={(e) => {
                                e.preventDefault();
                                go();
                            }}
                        >
                            <TextField
                                label="From"
                                type="date"
                                value={f.from}
                                onChange={(from) =>
                                    setF((x) => ({ ...x, from }))
                                }
                            />
                            <TextField
                                label="To"
                                type="date"
                                value={f.to}
                                onChange={(to) => setF((x) => ({ ...x, to }))}
                            />
                            <TextField
                                label="Status"
                                value={f.status}
                                onChange={(status) =>
                                    setF((x) => ({ ...x, status }))
                                }
                                hint="For example: outstanding, missing, approved"
                            />
                            <TextField
                                label="Search"
                                value={f.search}
                                onChange={(search) =>
                                    setF((x) => ({ ...x, search }))
                                }
                            />
                            {(props.branches?.length ?? 0) > 1 && (
                                <SelectField
                                    label="Branch"
                                    value={f.branch}
                                    onChange={(branch) =>
                                        setF((x) => ({ ...x, branch }))
                                    }
                                    options={props.branches ?? []}
                                    empty="All"
                                />
                            )}
                            {props.subject && (
                                <SelectField
                                    label={
                                        props.subject.kind === 'staff'
                                            ? 'Staff member'
                                            : props.subject.kind === 'store'
                                              ? 'Store'
                                              : 'Office'
                                    }
                                    value={f.subject}
                                    onChange={(subject) =>
                                        setF((x) => ({ ...x, subject }))
                                    }
                                    options={props.subject.options}
                                    empty="Choose"
                                />
                            )}
                            <div className="flex items-end">
                                <Button type="submit">Apply</Button>
                            </div>
                        </form>
                    </PanelBody>
                </Panel>
            </div>
            <Panel>
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="border-b text-left text-xs text-muted-foreground">
                            <tr>
                                {Object.values(columns).map((c) => (
                                    <th
                                        key={c}
                                        className="px-3 py-2 font-medium"
                                    >
                                        {c}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={Object.keys(columns).length}
                                        className="px-3 py-6 text-muted-foreground"
                                    >
                                        Nothing to report.
                                    </td>
                                </tr>
                            ) : (
                                rows.map((row, i) => (
                                    <tr
                                        key={i}
                                        className="border-b align-top last:border-0"
                                    >
                                        {Object.keys(columns).map((k) => (
                                            <td key={k} className="px-3 py-2">
                                                {row[k] === null ||
                                                row[k] === undefined
                                                    ? ''
                                                    : String(row[k])}
                                            </td>
                                        ))}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
                {pages > 1 && (
                    <div className="flex items-center gap-2 px-3 py-2 text-sm print:hidden">
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={page <= 1}
                            onClick={() => go({ page: page - 1 })}
                        >
                            Previous
                        </Button>
                        <span>
                            Page {page} of {pages}
                        </span>
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={page >= pages}
                            onClick={() => go({ page: page + 1 })}
                        >
                            Next
                        </Button>
                    </div>
                )}
            </Panel>
        </>
    );
}
