import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelToolbar } from '@miles/ui/components/panel';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableRow,
} from '@miles/ui/components/ui/table';
import { Select } from '@/components/field';
import { download } from '@/routes/attachments';
import { index } from '@/routes/documents';

type Props = {
    type: string;
    types: Record<string, string>;
    documents: {
        id: string;
        name: string;
        record: string;
        recordUrl: string | null;
        uploadedBy: string;
        uploadedAt: string;
    }[];
};

/** Contracts, delivery notes and other typed documents across the records they support. */
export default function Documents({ type, types, documents }: Props) {
    return (
        <>
            <Head title="Documents register" />
            <PageHeader
                title="Documents register"
                description="Supporting documents by type, across bills, invoices, grants, budgets and journals you may see. Choose the type when attaching a document."
            />
            <Panel>
                <PanelToolbar>
                    <form method="get" action={index.url()}>
                        <label className="grid gap-1 text-xs font-medium text-muted-foreground">
                            Type
                            <Select
                                name="type"
                                defaultValue={type}
                                className="w-48"
                                onChange={(event) =>
                                    event.currentTarget.form?.submit()
                                }
                            >
                                {Object.entries(types).map(([key, label]) => (
                                    <option key={key} value={key}>
                                        {label}
                                    </option>
                                ))}
                            </Select>
                        </label>
                    </form>
                </PanelToolbar>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Document</TableHead>
                            <TableHead>Attached to</TableHead>
                            <TableHead>Added by</TableHead>
                            <TableHead>Date</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {documents.length === 0 && (
                            <TableEmpty colSpan={4}>
                                No {types[type]?.toLowerCase()} documents yet.
                            </TableEmpty>
                        )}
                        {documents.map((document) => (
                            <TableRow key={document.id}>
                                <TableCell>
                                    <a
                                        href={download.url(document.id)}
                                        className="text-primary hover:underline"
                                    >
                                        {document.name}
                                    </a>
                                </TableCell>
                                <TableCell className="capitalize">
                                    {document.recordUrl ? (
                                        <Link
                                            href={document.recordUrl}
                                            className="hover:underline"
                                        >
                                            {document.record}
                                        </Link>
                                    ) : (
                                        document.record
                                    )}
                                </TableCell>
                                <TableCell>{document.uploadedBy}</TableCell>
                                <TableCell>{document.uploadedAt}</TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </Panel>
        </>
    );
}
