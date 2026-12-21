<?php

use App\Finance\Advances;
use App\Finance\ExportJobs;
use App\Finance\PaymentRuns;
use App\Finance\RecurringJournals;
use App\Models\PaymentRun;
use App\Models\RecurringJournal;
use App\Models\StaffAdvance;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Tenancy\CurrentTenant;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Retry events for shared modules (Finance, HR, Payroll) that are due.
Schedule::command('platform:outbox')->everyMinute()->withoutOverlapping();

// Post recurring journals that are due, for every organization.
Artisan::command('finance:recurring', function (RecurringJournals $recurring, CurrentTenant $tenant) {
    $organizations = RecurringJournal::acrossTenants()->where('active', true)->whereNotNull('next_on')->distinct()->pluck('organization_id');

    foreach ($organizations as $organizationId) {
        $workspace = Workspace::acrossTenants()->where('organization_id', $organizationId)->first();
        $organization = new Organization((string) $organizationId, (string) $workspace?->slug, (string) $workspace?->display_name, 'active', null, $workspace?->currency, $workspace?->timezone);

        $result = $tenant->run($organization, fn () => $recurring->runDue(CarbonImmutable::today()));
        $this->info(($workspace->slug ?? $organizationId).": {$result['posted']} posted, {$result['failed']} stopped.");
    }
})->purpose('Post the recurring journals that are due');
// Remind staff of overdue advances, every organization.
Artisan::command('finance:advance-reminders', function (Advances $advances, CurrentTenant $tenant) {
    $organizations = StaffAdvance::acrossTenants()->where('status', StaffAdvance::OPEN)->distinct()->pluck('organization_id');

    foreach ($organizations as $organizationId) {
        $workspace = Workspace::acrossTenants()->where('organization_id', $organizationId)->first();
        $organization = new Organization((string) $organizationId, (string) $workspace?->getAttribute('slug'), (string) $workspace?->display_name, 'active', null, $workspace?->currency, $workspace?->timezone);

        $sent = $tenant->run($organization, fn () => $advances->remindOverdue(CarbonImmutable::today(), (string) $workspace?->display_name));
        $this->info("{$organizationId}: {$sent} reminders sent.");
    }
})->purpose('Mail staff about advances past their date');
Schedule::command('finance:advance-reminders')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('finance:recurring')->dailyAt('01:00')->withoutOverlapping();

// Raise the payment runs whose day has come, for every organization (RFQ 5.5.10).
Artisan::command('finance:payment-runs', function (PaymentRuns $runs, CurrentTenant $tenant) {
    $organizations = PaymentRun::acrossTenants()->where('status', PaymentRun::SCHEDULED)->whereDate('run_on', '<=', CarbonImmutable::today())->distinct()->pluck('organization_id');

    foreach ($organizations as $organizationId) {
        $workspace = Workspace::acrossTenants()->where('organization_id', $organizationId)->first();
        $organization = new Organization((string) $organizationId, (string) $workspace?->getAttribute('slug'), (string) $workspace?->display_name, 'active', null, $workspace?->currency, $workspace?->timezone);

        $raised = $tenant->run($organization, fn () => $runs->raiseDue(CarbonImmutable::today()));
        $this->info("{$organizationId}: {$raised} payment runs raised.");
    }
})->purpose('Raise the payment requests of the payment runs that are due');
Schedule::command('finance:payment-runs')->dailyAt('06:00')->withoutOverlapping();

// Remove large exports a week after they were built (RFQ 6.4.06-08).
Artisan::command('finance:purge-exports', function (ExportJobs $exports) {
    $this->info($exports->purgeExpired().' exports removed.');
})->purpose('Remove the large exports that have passed their week');
Schedule::command('finance:purge-exports')->dailyAt('03:00')->withoutOverlapping();
