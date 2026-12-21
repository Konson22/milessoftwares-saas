import { Form, Head, Link } from '@inertiajs/react';
import { PageHeader } from '@miles/ui/components/page-header';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { show as showGrant } from '@/routes/grants';
import { show, store } from '@/routes/grants/layouts';

type Props = {
    grant: {
        id: string;
        code: string;
        title: string;
        donor: string;
        currency: string;
    };
    layouts: { id: string; name: string; template: string | null }[];
    templates: { key: string; name: string }[];
};

/**
 * A donor's own report layouts for a grant: the donor's categories mapped to
 * accounts, with the approved budget, reported as budget, period, cumulative,
 * variance and % spent.
 */
export default function GrantLayouts({ grant, layouts, templates }: Props) {
    return (
        <>
            <Head title={`Donor layouts ${grant.code}`} />
            <PageHeader
                title={`Donor layouts · ${grant.code}`}
                description={`${grant.title} · ${grant.donor} · budgets in ${grant.currency}`}
                actions={
                    <Link
                        href={showGrant(grant.id)}
                        className="text-sm text-primary hover:underline"
                    >
                        Back to the grant
                    </Link>
                }
            />
            <Panel className="mb-3">
                <PanelHeader title="Layouts" />
                <PanelBody>
                    {layouts.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No layout yet. Start from one of the examples below.
                        </p>
                    ) : (
                        <ul className="grid gap-1 text-sm">
                            {layouts.map((layout) => (
                                <li key={layout.id}>
                                    <Link
                                        href={show(layout.id)}
                                        className="text-primary hover:underline"
                                    >
                                        {layout.name}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </PanelBody>
            </Panel>
            <Panel>
                <PanelHeader
                    title="Start from an example"
                    description="Accounts are mapped as a starting point: change them, and enter the donor's approved budget per category."
                />
                <PanelBody className="flex flex-wrap gap-2">
                    {templates.map((template) => (
                        <Form key={template.key} {...store.form(grant.id)}>
                            {({ processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="template"
                                        value={template.key}
                                    />
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        {template.name}
                                    </Button>
                                </>
                            )}
                        </Form>
                    ))}
                </PanelBody>
            </Panel>
        </>
    );
}
