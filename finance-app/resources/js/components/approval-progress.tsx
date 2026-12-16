export type ApprovalProgressData = {
    required: number;
    given: number;
    steps: {
        by: string;
        decision: 'approved' | 'rejected';
        comment: string | null;
        onBehalfOf: string | null;
        at: string;
    }[];
};

/**
 * Who has decided on a journal or payment so far, with their comments
 * (App\Finance\ApprovalLevels::progress). Silent while a single approval is
 * needed and nobody has decided yet.
 */
export function ApprovalProgress({
    approvals,
}: {
    approvals: ApprovalProgressData;
}) {
    if (approvals.required <= 1 && approvals.steps.length === 0) {
        return null;
    }

    return (
        <div className="grid gap-0.5 text-xs text-muted-foreground">
            {approvals.required > 1 && (
                <span className="font-medium text-foreground">
                    {approvals.given} of {approvals.required} approvals
                </span>
            )}
            {approvals.steps.map((step, index) => (
                <span key={index}>
                    {step.decision === 'approved' ? 'Approved' : 'Rejected'} by{' '}
                    {step.by}
                    {step.onBehalfOf && ` for ${step.onBehalfOf}`},{' '}
                    {new Date(step.at).toLocaleString()}
                    {step.comment && `: ${step.comment}`}
                </span>
            ))}
        </div>
    );
}
