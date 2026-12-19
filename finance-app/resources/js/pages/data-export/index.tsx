import { Form, Head } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { download } from '@/routes/data-export';

/**
 * Everything the organization holds in Finance, as one zip.
 */
export default function DataExport() {
    return (
        <>
            <Head title="Export all data" />
            <PageHeader
                title="Export all data"
                description="A zip with one CSV file per record type, the supporting documents and a manifest with counts and checksums. Amounts are whole minor units. Passwords and platform credentials are never included. Each download is recorded in the audit trail."
            />
            <Panel>
                <PanelBody>
                    <Form {...download.form()} disableWhileProcessing>
                        <Button type="submit">Download export</Button>
                    </Form>
                </PanelBody>
            </Panel>
        </>
    );
}
