<?php

namespace App\Logbook;

use App\Logbook\Models\AllocationRule;
use App\Logbook\Models\ApprovalRule;
use App\Logbook\Models\AssetPolicy;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetTemplate;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Backup;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Dispatch;
use App\Logbook\Models\Entry;
use App\Logbook\Models\ImportBatch;
use App\Logbook\Models\Investigation;
use App\Logbook\Models\Location;
use App\Logbook\Models\Logbook;
use App\Logbook\Models\LogCategory;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\OrgDepartment;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalParty;
use App\Logbook\Models\ReportDefinition;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\Schedule;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\Shift;
use App\Logbook\Models\Task;
use App\Logbook\Models\TaskSeries;
use App\Logbook\Models\Track;
use App\Logbook\Models\Verification;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Who did what in Logbook. Called inside the change's transaction, so an
 * event exists exactly when the change does. Append-only (a PostgreSQL
 * trigger refuses updates and deletes); no route changes it. Details hold
 * names, statuses and before/after of assignments and dates, never entry
 * values or files.
 */
final class AuditTrail
{
    /**
     * @param  array<string, mixed>  $details
     */
    public static function record(string $action, Model $subject, ?User $user, array $details = []): AuditEvent
    {
        [$type, $label, $logbookId] = match (true) {
            $subject instanceof Logbook => ['logbook', $subject->name, $subject->id],
            $subject instanceof LogSheet => ['log_sheet', $subject->code.' · '.$subject->name, $subject->logbook_id],
            $subject instanceof Entry => ['entry', ($subject->reference ?? 'Draft').' · '.$subject->sheet->name, $subject->logbook_id],
            $subject instanceof Task => ['task', $subject->reference.' · '.$subject->title, $subject->logbook_id],
            $subject instanceof TaskSeries => ['task_series', 'Recurring · '.$subject->title, $subject->logbook_id],
            $subject instanceof Schedule => ['schedule', 'Schedule · '.$subject->sheet->code.' · '.$subject->sheet->name, $subject->logbook_id],
            $subject instanceof ScheduleOccurrence => ['occurrence', $subject->sheet->code.' due '.$subject->occurs_on->toDateString(), $subject->logbook_id],
            $subject instanceof LogException => ['exception', $subject->reference.' · '.$subject->title, $subject->logbook_id],
            $subject instanceof LogResource => ['resource', $subject->label(), null],
            $subject instanceof Location => ['location', $subject->name, null],
            $subject instanceof AssetTemplate => ['asset_template', 'Asset template · '.$subject->name, null],
            $subject instanceof ResourceCategory => ['resource_category', 'Asset category · '.$subject->name, null],
            $subject instanceof Shift => ['shift', $subject->label(), $subject->logbook_id],
            $subject instanceof Investigation => ['investigation', $subject->reference.' · '.$subject->title, $subject->logbook_id],
            $subject instanceof Dispatch => ['dispatch', 'Trip · '.$subject->resource->code.' · '.$subject->planned_on->toDateString(), $subject->logbook_id],
            $subject instanceof Person => ['person', 'Person · '.$subject->name, null],
            $subject instanceof Maintenance => ['maintenance', $subject->reference.' · '.$subject->title, null],
            $subject instanceof Verification => ['verification', $subject->reference.' · '.$subject->title, null],
            $subject instanceof RentalAgreement => ['rental', 'Rental '.$subject->reference, null],
            $subject instanceof RentalParty => ['rental_party', 'Rental party · '.$subject->name, null],
            $subject instanceof AssetRequest => ['asset_request', $subject->reference.' · '.$subject->purpose, null],
            $subject instanceof Track => ['track', 'Route · '.$subject->user->name.' · '.$subject->started_at->format('Y-m-d H:i'), $subject->logbook_id],
            $subject instanceof LogCategory => ['log_category', 'Logsheet category · '.$subject->name, null],
            $subject instanceof ReportDefinition => ['report', 'Saved report · '.$subject->name, null],
            $subject instanceof AllocationRule => ['allocation_rule', 'Allocation rule · '.$subject->name.' v'.$subject->version, null],
            $subject instanceof PolicyException => ['policy_exception', 'Policy exception '.$subject->reference, null],
            $subject instanceof AssetPolicy => ['asset_policy', 'Policy · '.$subject->title, null],
            $subject instanceof Branch => ['branch', 'Branch · '.$subject->name, null],
            $subject instanceof OrgDepartment => ['department', 'Department · '.$subject->name, null],
            $subject instanceof ImportBatch => ['import', 'Import '.$subject->reference, null],
            $subject instanceof Backup => ['backup', 'Backup '.$subject->reference, null],
            $subject instanceof ApprovalRule => ['approval_rule', 'Approval rule · '.(ApprovalFlow::TYPES[$subject->request_type] ?? $subject->request_type), null],
            default => throw new InvalidArgumentException('Logsheet does not audit '.$subject::class),
        };

        return AuditEvent::query()->create([
            'action' => $action,
            'subject_type' => $type,
            'subject_id' => $subject->getKey(),
            'subject_label' => mb_substr($label, 0, 255),
            'logbook_id' => $logbookId,
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'details' => array_filter($details, fn ($value) => $value !== null) ?: null,
        ]);
    }

    /**
     * A data export (brief §28: sensitive exports are audited): which
     * report, with which filters, by whom. No subject row; the report key.
     *
     * @param  array<string, mixed>  $details
     */
    public static function export(string $report, User $user, array $details = []): AuditEvent
    {
        return AuditEvent::query()->create([
            'action' => 'report.exported',
            'subject_type' => 'report',
            'subject_id' => null,
            'subject_label' => mb_substr('Export · '.$report, 0, 255),
            'logbook_id' => null,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'details' => array_filter(['report' => $report, ...$details], fn ($value) => $value !== null) ?: null,
        ]);
    }
}
