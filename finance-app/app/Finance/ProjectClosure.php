<?php

namespace App\Finance;

use App\Models\Bill;
use App\Models\DimensionValue;
use App\Models\JournalLine;
use App\Models\PaymentRequest;
use App\Models\StaffAdvance;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing a project: refused while money or paperwork still hangs on it, with
 * a reason, audited. A closed project takes no new lines from manual entries
 * (App\Finance\Ledger); reopening needs a reason too, and is audited.
 *
 * shortcut: held bill drafts and petty cash vouchers are not checked (their project is
 * not a column); add when they get one. Unreconciled bank lines belong to accounts, not projects.
 */
class ProjectClosure
{
    public function __construct(private readonly Audit $audit) {}

    /**
     * @return list<string> why the project cannot be closed yet; empty when it can
     */
    public function blockers(DimensionValue $project): array
    {
        $blockers = [];

        $open = PaymentRequest::query()->where('project_id', $project->id)->whereIn('status', PaymentRequest::OPEN)->count();
        if ($open > 0) {
            $blockers[] = "{$open} payment request(s) are still waiting for review, approval or payment.";
        }

        $advances = StaffAdvance::query()->where('status', StaffAdvance::OPEN)->whereHas('paymentRequest', fn ($q) => $q->where('project_id', $project->id))->count();
        if ($advances > 0) {
            $blockers[] = "{$advances} staff advance(s) charged to it are not accounted for.";
        }

        $bills = Bill::query()->whereColumn('paid_minor', '<', 'total_minor')
            ->whereIn('journal_id', JournalLine::query()->where('project_id', $project->id)->select('journal_id'))->count();
        if ($bills > 0) {
            $blockers[] = "{$bills} supplier bill(s) with spending on it are unpaid.";
        }

        $children = DimensionValue::query()->where('parent_id', $project->id)->where('active', true)->count();
        if ($children > 0) {
            $blockers[] = "{$children} project(s) under it are still open.";
        }

        return $blockers;
    }

    public function close(DimensionValue $project, string $reason, User $by): void
    {
        DB::transaction(function () use ($project, $reason, $by) {
            $project = DimensionValue::query()->lockForUpdate()->findOrFail($project->id);
            if (! $project->active) {
                return;
            }
            $blockers = $this->blockers($project);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['active' => "{$project->label()} cannot be closed: ".implode(' ', $blockers)]);
            }
            $project->forceFill(['active' => false])->save();
            $this->audit->record('project.closed', $project, ['active' => true], ['active' => false, 'reason' => $reason], $by);
        });
    }

    public function reopen(DimensionValue $project, string $reason, User $by): void
    {
        DB::transaction(function () use ($project, $reason, $by) {
            $project = DimensionValue::query()->lockForUpdate()->findOrFail($project->id);
            if ($project->active) {
                return;
            }
            $project->forceFill(['active' => true])->save();
            $this->audit->record('project.reopened', $project, ['active' => false], ['active' => true, 'reason' => $reason], $by);
        });
    }
}
