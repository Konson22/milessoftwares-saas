import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, PanelBody, PanelHeader } from '@miles/ui/components/panel';
import { Button } from '@miles/ui/components/ui/button';
import { Badge, SelectField, TextField } from '@/components/fields';
import { PageHeader } from '@/components/page-header';
import { Toggle } from '@/components/work';
import type { Option } from '@/lib/logbook';
import * as routes from '@/routes/approval-rules';

type Rule = {
    id: string;
    requestType: string;
    type: string;
    branchId: string | null;
    departmentId: string | null;
    categoryId: string | null;
    scope: string;
    step1ApproverId: string | null;
    step1: string;
    twoSteps: boolean;
    step2ApproverId: string | null;
    step2: string | null;
    dueDays: number;
    escalateTo: string | null;
    escalate: string;
    active: boolean;
};

type Props = {
    rules: Rule[];
    types: Record<string, string>;
    members: Option[];
    departments: Option[];
    branches: Option[];
    categories: Option[];
};

/**
 * Approval rules (ADR-0039 D1, brief §11): who approves which requests, in
 * one or two steps, by when, and who hears when it is late.
 */
export default function ApprovalRules(props: Props) {
    return (
        <>
            <Head title="Approval rules" />
            <PageHeader
                title="Approval rules"
                description="Without a rule, anyone holding the approve permission decides, in one step. A rule can name the approver, add a second step by someone else, set when a request is overdue and who hears about it. The most specific rule decides: category, then department, then branch."
            />
            <Panel>
                <PanelHeader title="New rule" />
                <PanelBody>
                    <Toggle label="Add a rule">
                        {(done) => <RuleForm {...props} onDone={done} />}
                    </Toggle>
                </PanelBody>
            </Panel>
            <Panel>
                {props.rules.length === 0 ? (
                    <PanelBody>
                        <p className="text-sm text-muted-foreground">
                            No rules: every approval is one step by any
                            approver.
                        </p>
                    </PanelBody>
                ) : (
                    <ul className="divide-y">
                        {props.rules.map((r) => (
                            <li
                                key={r.id}
                                className="grid gap-1 px-4 py-3 text-sm"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">
                                        {r.type}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {r.scope}
                                    </span>
                                    {!r.active && <Badge>Off</Badge>}
                                </div>
                                <div>
                                    Step 1: {r.step1}
                                    {r.twoSteps && <> · Step 2: {r.step2}</>} ·
                                    overdue after {r.dueDays} day(s) · escalate
                                    to {r.escalate}
                                </div>
                                <Toggle label="Change" variant="outline">
                                    {(done) => (
                                        <RuleForm
                                            {...props}
                                            rule={r}
                                            onDone={done}
                                        />
                                    )}
                                </Toggle>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
        </>
    );
}

function RuleForm({
    types,
    members,
    departments,
    branches,
    categories,
    rule,
    onDone,
}: Props & { rule?: Rule; onDone: () => void }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [data, setData] = useState({
        request_type: rule?.requestType ?? 'transfer',
        branch_id: rule?.branchId ?? '',
        department_id: rule?.departmentId ?? '',
        category_id: rule?.categoryId ?? '',
        step1_approver_id: rule?.step1ApproverId ?? '',
        two_steps: rule?.twoSteps ?? false,
        step2_approver_id: rule?.step2ApproverId ?? '',
        due_days: String(rule?.dueDays ?? 3),
        escalate_to: rule?.escalateTo ?? '',
        active: rule?.active ?? true,
    });
    const set = (patch: Partial<typeof data>) =>
        setData((d) => ({ ...d, ...patch }));

    return (
        <form
            className="grid gap-3 md:grid-cols-3"
            onSubmit={(e) => {
                e.preventDefault();
                const options = { preserveScroll: true, onSuccess: onDone };
                if (rule) {
                    router.put(routes.update(rule.id).url, data, options);
                } else {
                    router.post(routes.store().url, data, options);
                }
            }}
        >
            <SelectField
                label="Approves"
                value={data.request_type}
                onChange={(request_type) => set({ request_type })}
                options={Object.entries(types).map(([value, label]) => ({
                    value,
                    label,
                }))}
                error={errors.request_type}
            />
            <SelectField
                label="Branch (optional)"
                value={data.branch_id}
                onChange={(branch_id) => set({ branch_id })}
                options={branches}
                empty="Any branch"
            />
            <SelectField
                label="Department (optional)"
                value={data.department_id}
                onChange={(department_id) => set({ department_id })}
                options={departments}
                empty="Any department"
                error={errors.department_id}
            />
            <SelectField
                label="Asset category (optional)"
                value={data.category_id}
                onChange={(category_id) => set({ category_id })}
                options={categories}
                empty="Any category"
                error={errors.category_id}
            />
            <SelectField
                label="Step 1 approver"
                value={data.step1_approver_id}
                onChange={(step1_approver_id) => set({ step1_approver_id })}
                options={members}
                empty="Anyone who approves these"
                error={errors.step1_approver_id}
            />
            <label className="flex items-end gap-2 pb-2 text-sm">
                <input
                    type="checkbox"
                    checked={data.two_steps}
                    onChange={(e) => set({ two_steps: e.target.checked })}
                />
                A second approval step
            </label>
            {data.two_steps && (
                <SelectField
                    label="Step 2 approver"
                    value={data.step2_approver_id}
                    onChange={(step2_approver_id) => set({ step2_approver_id })}
                    options={members}
                    empty="Any other approver"
                    error={errors.step2_approver_id}
                />
            )}
            <TextField
                label="Overdue after (days)"
                inputMode="numeric"
                value={data.due_days}
                onChange={(due_days) => set({ due_days })}
                error={errors.due_days}
            />
            <SelectField
                label="Escalate to"
                value={data.escalate_to}
                onChange={(escalate_to) => set({ escalate_to })}
                options={members}
                empty="Every approver"
                error={errors.escalate_to}
            />
            <label className="flex items-end gap-2 pb-2 text-sm">
                <input
                    type="checkbox"
                    checked={data.active}
                    onChange={(e) => set({ active: e.target.checked })}
                />
                In use
            </label>
            <div className="md:col-span-3">
                <Button type="submit">Save rule</Button>
            </div>
        </form>
    );
}
