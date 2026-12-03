<?php

namespace App\Console\Commands;

use App\Logbook\AllocationPolicy;
use App\Logbook\Approvals;
use App\Logbook\AssetAvailability;
use App\Logbook\AssetCheckouts;
use App\Logbook\AssetRequests;
use App\Logbook\Deliveries;
use App\Logbook\Handovers;
use App\Logbook\MaintenancePlans;
use App\Logbook\Reminders;
use App\Logbook\RentalReminders;
use App\Logbook\Schedules;
use App\Logbook\Tasks;
use App\Logbook\Tracks;
use App\Logbook\Transfers;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Throwable;

/**
 * Logbook's clock (ADR-0026), every minute from the scheduler: for each
 * workspace Central still shows Logbook for, it makes the next day's
 * recurring tasks and scheduled occurrences (catching up after an
 * outage), marks missed occurrences, sends due reminders, and retries
 * email and push deliveries. Every step is safe to run twice or at once
 * (unique keys and row locks); a workspace that fails is logged and the
 * others go on. Nothing depends on one process staying up: a missed
 * minute is caught up by the next.
 */
class RunOperations extends Command
{
    protected $signature = 'logbook:operations {--workspace= : One organization id only}';

    protected $description = 'Make recurring tasks and expected entries, settle missed ones and send due reminders';

    public function handle(PlatformApi $platform, CurrentTenant $tenant): int
    {
        $now = CarbonImmutable::now();
        // Every organization Logbook has seen: provisioned, or opened by a member.
        $ids = Workspace::query()->withoutGlobalScopes()->select('organization_id')
            ->union(WorkspaceMember::query()->withoutGlobalScopes()->select('organization_id'))
            ->pluck('organization_id')->unique()
            ->when($this->option('workspace'), fn ($c, $id) => $c->filter(fn ($org) => $org === $id))
            ->values();

        $failed = 0;
        foreach ($ids as $organizationId) {
            try {
                $organization = $platform->organization((string) $organizationId);
            } catch (NotVisible) {
                continue;
            } catch (PlatformUnavailable $e) {
                $this->warn("Central unavailable for {$organizationId}: {$e->getMessage()}");
                $failed++;

                continue;
            }

            try {
                $counts = $tenant->run($organization, fn () => [
                    'tasks' => Tasks::generate($now),
                    'occurrences' => Schedules::generate($now),
                    'missed' => Schedules::settle($now),
                    // Preventive maintenance that came due (ADR-0034 phase 2).
                    'maintenance_due' => MaintenancePlans::generate($now),
                    'reminders' => Reminders::sendDue($now),
                    // Upcoming, due and overdue returns; hires starting today (ADR-0035 R3).
                    'rental_notices' => RentalReminders::send($now),
                    // Tentative holds past their hold time stop counting (ADR-0036).
                    'holds_expired' => AssetAvailability::expireHolds(),
                    // Bookings past their end complete or expire; finished requests close (ADR-0036 phase 2).
                    'bookings_settled' => AssetRequests::sweep($now),
                    // Overdue check-outs: notices and escalation, never cancellation (ADR-0036 A8).
                    'checkouts_overdue' => AssetCheckouts::overdue($now),
                    // Flags on bookings clear once the restriction or maintenance is gone (phase 4).
                    'bookings_rechecked' => AssetAvailability::recheckFlagged(),
                    // Policy exceptions past expiry: expired, their allocations flagged, never ended (ADR-0039).
                    'exceptions_expired' => AllocationPolicy::sweep($now),
                    // Custody due back soon or overdue, replacements included (ADR-0039 A2).
                    'returns_reminded' => Handovers::remind($now),
                    // Dispatched transfers past their expected arrival (ADR-0039 B2).
                    'transfers_unconfirmed' => Transfers::remindUnconfirmed($now),
                    // Requests past their approval due date, escalated once (ADR-0039 D2).
                    'approvals_escalated' => Approvals::escalate($now),
                    // Email and push the queue has not sent yet, and those due a retry.
                    'deliveries' => Deliveries::sweep($now),
                    'receipts' => Deliveries::checkReceipts($now),
                    // Routes past their retention (ADR-0028).
                    'routes_removed' => Tracks::prune($now),
                ]);
                if ($this->output->isVerbose()) {
                    $this->line($organization->slug.': '.json_encode($counts));
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("{$organization->slug}: {$e->getMessage()}");
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
