<?php

use App\Http\Controllers\AccountabilityController;
use App\Http\Controllers\AllocationPolicyController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AssetOverviewController;
use App\Http\Controllers\AssetPolicyController;
use App\Http\Controllers\AssetRequestController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BookingPolicyController;
use App\Http\Controllers\BookingReportController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ClassificationController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DispatchController;
use App\Http\Controllers\EntryController;
use App\Http\Controllers\ExceptionController;
use App\Http\Controllers\HandoverController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\StartController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InvestigationController;
use App\Http\Controllers\LogbookController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\MovementController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\PeopleController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\RentalController;
use App\Http\Controllers\ReportCenterController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SavedReportController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\SheetController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\ThresholdController;
use App\Http\Controllers\TrackController;
use App\Http\Middleware\EnsureAssetReach;
use App\Http\Middleware\RememberMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Miles\PlatformClient\PlatformConfig;

/*
|--------------------------------------------------------------------------
| Miles Logbook (ADR-0025)
|--------------------------------------------------------------------------
|
| Served at {workspace}/assets. The "platform" middleware resolves the
| workspace from the host and requires a signed-in member whose platform
| access allows Logbook (an unentitled workspace answers 404). Each route
| checks its catalog permission; the domain (App\Logbook) checks which
| logbooks and sheets the member reaches (404 outside), lifecycle state
| and separation of duties.
|
*/

// Not connected yet (fresh checkout, no .env): boot without product routes.
if (! app(PlatformConfig::class)->configured()) {
    return;
}

Route::prefix(app(PlatformConfig::class)->path())
    ->middleware(['web', 'platform', RememberMember::class, EnsureAssetReach::class])
    ->whereUuid(['entry', 'attachment', 'logbook', 'sheet', 'grant', 'task', 'series', 'file', 'exception', 'schedule', 'occurrence', 'notification', 'resource', 'location'])
    ->group(function () {
        // The front door is the asset overview; the organization dashboard sits at resources/overview.
        Route::get('/', AssetOverviewController::class)->name('resources.overview');
        Route::get('resources/overview', StartController::class)->name('organization.dashboard');
        Route::get('dashboard', HomeController::class)->name('home');

        // Entries: readers reach what Access::entries() allows; authors change their own.
        Route::get('entries', [EntryController::class, 'index'])->name('entries.index');
        Route::get('entries/{entry}', [EntryController::class, 'show'])->name('entries.show');
        Route::get('attachments/{attachment}', [EntryController::class, 'download'])->name('attachments.show');
        Route::get('entries/{entry}/pdf', [EntryController::class, 'pdf'])->middleware('throttle:30,1')->name('entries.pdf');
        // ADR-0037 A11: the author or a logbook manager (checked in Entries).
        Route::post('entries/{entry}/correction', [EntryController::class, 'requestCorrection'])->middleware('throttle:30,1')->name('entries.correction');
        Route::middleware('can:assets.entries.create')->group(function () {
            Route::get('entries/new', [EntryController::class, 'create'])->name('entries.create');
            Route::post('entries', [EntryController::class, 'store'])->middleware('throttle:60,1')->name('entries.store');
            Route::get('entries/{entry}/edit', [EntryController::class, 'edit'])->name('entries.edit');
            Route::put('entries/{entry}', [EntryController::class, 'update'])->name('entries.update');
            Route::post('entries/{entry}/submit', [EntryController::class, 'submit'])->name('entries.submit');
            // ADR-0037 A10: session events and handovers.
            Route::post('entries/{entry}/session-events', [EntryController::class, 'sessionEvent'])->middleware('throttle:60,1')->name('entries.session-events');
            Route::post('session-events/{event}/answer', [EntryController::class, 'answerHandover'])->name('session-events.answer');
            Route::delete('entries/{entry}', [EntryController::class, 'destroy'])->name('entries.destroy');
            Route::post('entries/{entry}/attachments', [EntryController::class, 'attach'])->middleware('throttle:30,1')->name('attachments.store');
            Route::delete('attachments/{attachment}', [EntryController::class, 'detach'])->name('attachments.destroy');
        });

        // Reviews: never one's own entry (App\Logbook\Entries::review).
        Route::middleware('can:assets.entries.review')->group(function () {
            Route::get('reviews', [ReviewController::class, 'index'])->name('reviews.index');
            Route::post('entries/{entry}/review', [ReviewController::class, 'decide'])->name('reviews.decide');
        });

        // Logbooks and sheets: read within reach; configured by managers.
        Route::get('logbooks', [LogbookController::class, 'index'])->name('logbooks.index');
        Route::get('logbooks/{logbook}', [LogbookController::class, 'show'])->name('logbooks.show');
        Route::get('sheets/{sheet}', [SheetController::class, 'show'])->name('sheets.show');
        Route::middleware('can:assets.manage')->group(function () {
            Route::post('logbooks', [LogbookController::class, 'store'])->name('logbooks.store');
            // ADR-0037 A8: a logbook with its sheets, schedules and assignments in one step.
            Route::get('packages', [PackageController::class, 'index'])->name('packages.index');
            Route::post('packages', [PackageController::class, 'install'])->middleware('throttle:10,1')->name('packages.install');
            Route::put('logbooks/{logbook}', [LogbookController::class, 'update'])->name('logbooks.update');
            Route::post('logbooks/{logbook}/archive', [LogbookController::class, 'archive'])->name('logbooks.archive');
            Route::post('logbooks/{logbook}/restore', [LogbookController::class, 'restore'])->name('logbooks.restore');
            Route::post('logbooks/{logbook}/access', [LogbookController::class, 'grant'])->name('logbooks.access.store');
            Route::delete('access/{grant}', [LogbookController::class, 'revoke'])->name('logbooks.access.destroy');

            Route::post('logbooks/{logbook}/sheets', [SheetController::class, 'store'])->name('sheets.store');
            Route::get('logbooks/{logbook}/starters', [SheetController::class, 'starters'])->name('sheets.starters');
            Route::post('logbooks/{logbook}/starters', [SheetController::class, 'fromStarter'])->name('sheets.from-starter');
            Route::get('sheets/{sheet}/template', [SheetController::class, 'template'])->name('sheets.template');
            Route::put('sheets/{sheet}', [SheetController::class, 'update'])->name('sheets.update');
            Route::put('sheets/{sheet}/draft', [SheetController::class, 'saveDraft'])->name('sheets.draft.save');
            Route::delete('sheets/{sheet}/draft', [SheetController::class, 'discardDraft'])->name('sheets.draft.destroy');
            Route::post('sheets/{sheet}/publish', [SheetController::class, 'publish'])->name('sheets.publish');
            Route::post('sheets/{sheet}/duplicate', [SheetController::class, 'duplicate'])->name('sheets.duplicate');
            Route::post('sheets/{sheet}/archive', [SheetController::class, 'archive'])->name('sheets.archive');
            Route::post('sheets/{sheet}/restore', [SheetController::class, 'restore'])->name('sheets.restore');
            // ADR-0037 A7: warning and critical bands, and what they set off.
            Route::post('sheets/{sheet}/thresholds', [ThresholdController::class, 'store'])->whereUuid('sheet')->name('sheets.thresholds.store');
            Route::put('sheets/{sheet}/thresholds/{threshold}', [ThresholdController::class, 'update'])->whereUuid(['sheet', 'threshold'])->name('sheets.thresholds.update');
            Route::delete('sheets/{sheet}/thresholds/{threshold}', [ThresholdController::class, 'destroy'])->whereUuid(['sheet', 'threshold'])->name('sheets.thresholds.destroy');
        });

        // People: invite, add and give Logbook roles from Logbook itself
        // (Central decides; ApplicationPeopleManagers lets the Manager through).
        Route::middleware('can:assets.people.manage')->prefix('people')->name('people.')->group(function () {
            Route::get('/', [PeopleController::class, 'index'])->name('index');
            Route::get('invite', [PeopleController::class, 'invitePage'])->name('invite.create');
            Route::post('invitations', [PeopleController::class, 'invite'])->middleware('throttle:30,60')->name('invite');
            Route::post('invitations/{invitation}/cancel', [PeopleController::class, 'cancelInvitation'])->whereUuid('invitation')->name('invitations.cancel');
            Route::post('accounts', [PeopleController::class, 'addAccount'])->middleware('throttle:30,60')->name('accounts.store');
            Route::post('roles', [PeopleController::class, 'giveRole'])->name('roles.store');
            Route::post('roles/revoke', [PeopleController::class, 'takeBackRole'])->name('roles.revoke');
            Route::post('logbooks', [PeopleController::class, 'addToLogbook'])->name('logbooks.store');
            // ADR-0033: personnel profiles, with or without an account.
            Route::post('profiles', [PersonController::class, 'store'])->middleware('throttle:60,60')->name('profiles.store');
            Route::post('profiles/member', [PersonController::class, 'forMember'])->name('profiles.member');
            Route::get('profiles/{person}', [PersonController::class, 'show'])->whereUuid('person')->name('profiles.show');
            Route::put('profiles/{person}', [PersonController::class, 'update'])->whereUuid('person')->name('profiles.update');
            Route::post('profiles/{person}/link', [PersonController::class, 'link'])->whereUuid('person')->name('profiles.link');
        });

        // Departments: listed for people managers, added and renamed by one for the whole workspace.
        Route::middleware('can:assets.people.manage')->prefix('departments')->name('departments.')->group(function () {
            Route::get('/', [DepartmentController::class, 'index'])->name('index');
            Route::post('/', [DepartmentController::class, 'store'])->middleware('throttle:30,60')->name('store');
            Route::put('{department}', [DepartmentController::class, 'update'])->whereUuid('department')->middleware('throttle:30,60')->name('update');
        });

        // Reports and exports, within the logbooks the member reaches.
        Route::middleware('can:assets.reports.view')->group(function () {
            Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
            // ADR-0039 D3: the reporting centre.
            Route::get('reports/center', [ReportCenterController::class, 'index'])->name('reports.center');
            Route::get('reports/center/{report}', [ReportCenterController::class, 'show'])->where('report', '[a-z_]+')->name('reports.center.show');
            // ADR-0037 A13: saved report definitions.
            Route::post('reports/saved', [SavedReportController::class, 'store'])->name('reports.saved.store');
            Route::get('reports/saved/{report}', [SavedReportController::class, 'open'])->whereUuid('report')->name('reports.saved.open');
            Route::put('reports/saved/{report}', [SavedReportController::class, 'update'])->whereUuid('report')->name('reports.saved.update');
            Route::delete('reports/saved/{report}', [SavedReportController::class, 'destroy'])->whereUuid('report')->name('reports.saved.destroy');
            // ADR-0033: downloads need Export reports as well as Read reports.
            Route::middleware('can:assets.reports.export')->group(function () {
                Route::get('reports/center/{report}.{format}', [ReportCenterController::class, 'export'])->where(['report' => '[a-z_]+', 'format' => 'csv|xlsx|pdf'])
                    ->middleware('throttle:20,1')->name('reports.center.export');
                Route::get('reports/entries.csv', [ReportController::class, 'csv'])->middleware('throttle:10,1')->name('reports.csv');
                Route::get('reports/entries.pdf', [ReportController::class, 'pdf'])->middleware('throttle:10,1')->name('reports.pdf');
                Route::get('reports/sheet.pdf', [ReportController::class, 'paper'])->middleware('throttle:10,1')->name('reports.paper');
                Route::get('reports/activities.csv', [ReportController::class, 'activitiesCsv'])->middleware('throttle:10,1')->name('reports.activities-csv');
                Route::get('reports/stops.csv', [ReportController::class, 'stopsCsv'])->middleware('throttle:10,1')->name('reports.stops-csv');
                // ADR-0031: the asset and compliance reports.
                Route::get('reports/{report}.{format}', [ReportController::class, 'summaryExport'])->where(['report' => 'assets|compliance|departments|sessions', 'format' => 'csv|pdf'])
                    ->middleware('throttle:10,1')->name('reports.summary-export');
            });
            // ADR-0029: one entry opened over the report.
            Route::get('reports/records/{entry}', [ReportController::class, 'record'])->whereUuid('entry')->name('reports.record');
        });

        // Investigations (ADR-0029): permission checks in App\Logbook\Investigations.
        Route::prefix('investigations')->name('investigations.')->group(function () {
            Route::get('/', [InvestigationController::class, 'index'])->name('index');
            Route::get('new', [InvestigationController::class, 'create'])->name('create');
            Route::post('/', [InvestigationController::class, 'store'])->middleware('throttle:30,1')->name('store');
            Route::get('{investigation}', [InvestigationController::class, 'show'])->whereUuid('investigation')->name('show');
            Route::put('{investigation}', [InvestigationController::class, 'update'])->whereUuid('investigation')->name('update');
            Route::post('{investigation}/move', [InvestigationController::class, 'move'])->whereUuid('investigation')->name('move');
            Route::post('{investigation}/close', [InvestigationController::class, 'close'])->whereUuid('investigation')->name('close');
            Route::post('{investigation}/reopen', [InvestigationController::class, 'reopen'])->whereUuid('investigation')->name('reopen');
            Route::post('{investigation}/evidence', [InvestigationController::class, 'link'])->whereUuid('investigation')->middleware('throttle:120,1')->name('evidence.store');
            Route::post('{investigation}/evidence/{evidence}/remove', [InvestigationController::class, 'unlink'])->whereUuid(['investigation', 'evidence'])->name('evidence.remove');
            Route::post('{investigation}/notes', [InvestigationController::class, 'note'])->whereUuid('investigation')->middleware('throttle:120,1')->name('notes.store');
            Route::put('{investigation}/notes/{note}', [InvestigationController::class, 'revise'])->whereUuid(['investigation', 'note'])->name('notes.update');
            Route::post('{investigation}/tasks', [InvestigationController::class, 'task'])->whereUuid('investigation')->middleware('throttle:60,1')->name('tasks.store');
            Route::get('{investigation}/report.pdf', [InvestigationController::class, 'pdf'])->whereUuid('investigation')->middleware('throttle:10,1')->name('pdf');
        });

        // Operations (ADR-0026). Tasks: the assignee works them; tasks.manage gives, follows up and verifies.
        Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');
        Route::get('tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
        Route::post('tasks/{task}/start', [TaskController::class, 'start'])->name('tasks.start');
        Route::post('tasks/{task}/complete', [TaskController::class, 'complete'])->name('tasks.complete');
        Route::post('tasks/{task}/files', [TaskController::class, 'upload'])->middleware('throttle:30,1')->name('tasks.files.store');
        Route::delete('task-files/{file}', [TaskController::class, 'removeFile'])->name('tasks.files.destroy');
        Route::get('work-files/{file}', [TaskController::class, 'download'])->name('work-files.show');
        Route::middleware('can:assets.tasks.manage')->group(function () {
            Route::post('tasks', [TaskController::class, 'store'])->middleware('throttle:60,1')->name('tasks.store');
            Route::put('tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
            Route::post('tasks/{task}/assign', [TaskController::class, 'assign'])->name('tasks.assign');
            Route::post('tasks/{task}/verify', [TaskController::class, 'verify'])->name('tasks.verify');
            Route::post('tasks/{task}/cancel', [TaskController::class, 'cancel'])->name('tasks.cancel');
            Route::post('tasks/{task}/reopen', [TaskController::class, 'reopen'])->name('tasks.reopen');
            Route::post('task-series', [TaskController::class, 'storeSeries'])->name('task-series.store');
            Route::put('task-series/{series}', [TaskController::class, 'updateSeries'])->name('task-series.update');
            Route::post('task-series/{series}/pause', [TaskController::class, 'pauseSeries'])->name('task-series.pause');
            Route::post('task-series/{series}/resume', [TaskController::class, 'resumeSeries'])->name('task-series.resume');
            Route::post('task-series/{series}/end', [TaskController::class, 'endSeries'])->name('task-series.end');
        });

        // Exceptions: reported by those who record or review; followed up by tasks.manage.
        Route::get('exceptions', [ExceptionController::class, 'index'])->name('exceptions.index');
        Route::get('exceptions/{exception}', [ExceptionController::class, 'show'])->name('exceptions.show');
        Route::post('exceptions', [ExceptionController::class, 'store'])->middleware('throttle:60,1')->name('exceptions.store');
        Route::post('exceptions/{exception}/start', [ExceptionController::class, 'start'])->name('exceptions.start');
        Route::post('exceptions/{exception}/resolve', [ExceptionController::class, 'resolve'])->name('exceptions.resolve');
        Route::post('exceptions/{exception}/awaiting-parts', [ExceptionController::class, 'awaitParts'])->name('exceptions.awaiting-parts');
        Route::post('exceptions/{exception}/clear', [ExceptionController::class, 'clear'])->name('exceptions.clear');
        Route::post('exceptions/{exception}/files', [ExceptionController::class, 'upload'])->middleware('throttle:30,1')->name('exceptions.files.store');
        Route::delete('exception-files/{file}', [ExceptionController::class, 'removeFile'])->name('exceptions.files.destroy');
        Route::middleware('can:assets.tasks.manage')->group(function () {
            Route::post('exceptions/{exception}/assign', [ExceptionController::class, 'assign'])->name('exceptions.assign');
            Route::post('exceptions/{exception}/close', [ExceptionController::class, 'close'])->name('exceptions.close');
            Route::post('exceptions/{exception}/reopen', [ExceptionController::class, 'reopen'])->name('exceptions.reopen');
            Route::post('exceptions/{exception}/defer', [ExceptionController::class, 'defer'])->name('exceptions.defer');
            Route::post('exceptions/{exception}/duplicate', [ExceptionController::class, 'duplicate'])->name('exceptions.duplicate');
        });

        // Maintenance (ADR-0034 phase 2): who may do what is checked by MaintenanceWork.
        Route::get('maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
        Route::post('maintenance', [MaintenanceController::class, 'store'])->middleware('throttle:60,1')->name('maintenance.store');
        Route::get('maintenance/{maintenance}', [MaintenanceController::class, 'show'])->whereUuid('maintenance')->name('maintenance.show');
        foreach (['approve', 'reject', 'assign', 'schedule', 'start', 'complete', 'verify', 'cancel'] as $action) {
            Route::post("maintenance/{maintenance}/{$action}", [MaintenanceController::class, $action])->whereUuid('maintenance')->name("maintenance.{$action}");
        }
        Route::post('maintenance/{maintenance}/send-back', [MaintenanceController::class, 'sendBack'])->whereUuid('maintenance')->name('maintenance.send-back');
        Route::post('maintenance/{maintenance}/files', [MaintenanceController::class, 'upload'])->whereUuid('maintenance')->middleware('throttle:30,1')->name('maintenance.files.store');
        Route::delete('maintenance-files/{file}', [MaintenanceController::class, 'removeFile'])->name('maintenance.files.destroy');
        Route::post('resources/{resource}/maintenance-plans', [MaintenanceController::class, 'storePlan'])->whereUuid('resource')->name('resources.maintenance-plans.store');
        Route::put('resources/{resource}/maintenance-plans/{plan}', [MaintenanceController::class, 'updatePlan'])->whereUuid('resource')->name('resources.maintenance-plans.update');

        // Accountability (ADR-0034 phase 3): who may do what is checked by Transfers, Disposals,
        // Verifications, AssetDocuments and AssetCosts.
        // Allocation limits and policy exceptions (ADR-0039 phase A): AllocationPolicy and PolicyExceptions decide who may.
        Route::get('allocation-rules', [AllocationPolicyController::class, 'rules'])->name('allocation-rules.index');
        Route::post('allocation-rules', [AllocationPolicyController::class, 'storeRule'])->name('allocation-rules.store');
        Route::put('allocation-rules/{rule}', [AllocationPolicyController::class, 'reviseRule'])->whereUuid('rule')->name('allocation-rules.revise');
        Route::post('allocation-rules/{rule}/end', [AllocationPolicyController::class, 'endRule'])->whereUuid('rule')->name('allocation-rules.end');
        Route::get('policy-exceptions', [AllocationPolicyController::class, 'exceptions'])->name('policy-exceptions.index');
        Route::post('policy-exceptions', [AllocationPolicyController::class, 'storeException'])->middleware('throttle:60,1')->name('policy-exceptions.store');
        Route::post('policy-exceptions/{exception}/{decision}', [AllocationPolicyController::class, 'decide'])->whereUuid('exception')->whereIn('decision', ['approve', 'reject'])->name('policy-exceptions.decide');
        Route::post('policy-exceptions/{exception}/revoke', [AllocationPolicyController::class, 'revoke'])->whereUuid('exception')->name('policy-exceptions.revoke');
        Route::post('policy-exceptions/{exception}/cancel', [AllocationPolicyController::class, 'cancel'])->whereUuid('exception')->name('policy-exceptions.cancel');
        Route::post('policy-exceptions/{exception}/close', [AllocationPolicyController::class, 'close'])->whereUuid('exception')->name('policy-exceptions.close');
        // ADR-0039 E2 (RFP brief §30): backups, their restoration test and download.
        Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
        Route::post('backups', [BackupController::class, 'store'])->middleware('throttle:6,1')->name('backups.store');
        Route::post('backups/{backup}/verify', [BackupController::class, 'verify'])->whereUuid('backup')->middleware('throttle:6,1')->name('backups.verify');
        Route::get('backups/{backup}/download', [BackupController::class, 'download'])->whereUuid('backup')->name('backups.download');
        // ADR-0039 E1 (RFP brief §26): staged imports; Imports decides who may, per kind.
        Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
        Route::post('imports', [ImportController::class, 'store'])->middleware('throttle:20,1')->name('imports.store');
        Route::get('imports/templates/{kind}', [ImportController::class, 'template'])->whereIn('kind', ['assets', 'staff', 'places', 'custody'])->name('imports.template');
        Route::get('imports/{batch}', [ImportController::class, 'show'])->whereUuid('batch')->name('imports.show');
        Route::post('imports/{batch}/check', [ImportController::class, 'check'])->whereUuid('batch')->middleware('throttle:20,1')->name('imports.check');
        Route::post('imports/{batch}/execute', [ImportController::class, 'execute'])->whereUuid('batch')->name('imports.execute');
        Route::post('imports/{batch}/cancel', [ImportController::class, 'cancel'])->whereUuid('batch')->name('imports.cancel');
        Route::get('imports/{batch}/errors', [ImportController::class, 'errors'])->whereUuid('batch')->name('imports.errors');
        // The organization, kept by the Asset app (ADR-0040 O1): Organization and MemberScopes decide who may.
        Route::prefix('organization')->name('organization.')->group(function () {
            // ADR-0040 O5: the main account dashboard, or one branch's (?branch=).
            // Its old address, kept for bookmarks (the branch filter comes along).
            Route::get('dashboard', fn (Request $request) => to_route('organization.dashboard', $request->query()));
            Route::get('branches', [OrganizationController::class, 'branches'])->name('branches.index');
            Route::post('branches', [OrganizationController::class, 'storeBranch'])->name('branches.store');
            Route::get('branches/{branch}', [OrganizationController::class, 'showBranch'])->whereUuid('branch')->name('branches.show');
            Route::put('branches/{branch}', [OrganizationController::class, 'updateBranch'])->whereUuid('branch')->name('branches.update');
            Route::post('branches/{branch}/main', [OrganizationController::class, 'makeMain'])->whereUuid('branch')->name('branches.main');
            Route::get('{kind}', [OrganizationController::class, 'places'])->whereIn('kind', ['office', 'store'])->name('places.index');
            Route::post('{kind}', [OrganizationController::class, 'storePlace'])->whereIn('kind', ['office', 'store'])->name('places.store');
            Route::put('{kind}/{place}', [OrganizationController::class, 'updatePlace'])->whereIn('kind', ['office', 'store'])->whereUuid('place')->name('places.update');
            Route::get('staff', [OrganizationController::class, 'staff'])->name('staff.index');
            Route::post('staff', [OrganizationController::class, 'storeStaff'])->middleware('throttle:120,60')->name('staff.store');
            Route::put('staff/{person}', [OrganizationController::class, 'updateStaff'])->whereUuid('person')->name('staff.update');
            Route::get('access', [OrganizationController::class, 'access'])->name('access.index');
            Route::put('access/{user}', [OrganizationController::class, 'updateAccess'])->whereUuid('user')->name('access.update');
        });
        // Approvals inbox and approval rules (ADR-0039 D1, D2).
        Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals.index');
        Route::get('approval-rules', [ApprovalController::class, 'rules'])->name('approval-rules.index');
        Route::post('approval-rules', [ApprovalController::class, 'storeRule'])->name('approval-rules.store');
        Route::put('approval-rules/{rule}', [ApprovalController::class, 'updateRule'])->whereUuid('rule')->name('approval-rules.update');
        // Movement history (ADR-0039 phase B1): read by officers, reports and audit; corrections by officers.
        Route::get('movements', [MovementController::class, 'index'])->name('movements.index');
        Route::get('movements/export', [MovementController::class, 'export'])->middleware('throttle:10,1')->name('movements.export');
        Route::post('movements/{movement}/correct', [MovementController::class, 'correct'])->whereUuid('movement')->name('movements.correct');
        // Issue and return, temporary replacements (ADR-0039 phase A2): Handovers and Replacements decide who may.
        Route::get('handovers', [HandoverController::class, 'index'])->name('handovers.index');
        Route::post('custody/{assignment}/return', [HandoverController::class, 'startReturn'])->whereUuid('assignment')->middleware('throttle:60,1')->name('handovers.return');
        Route::post('handovers/{handover}/receive', [HandoverController::class, 'receive'])->whereUuid('handover')->name('handovers.receive');
        Route::post('handovers/{handover}/cancel', [HandoverController::class, 'cancel'])->whereUuid('handover')->name('handovers.cancel');
        Route::post('handovers/{handover}/acknowledge', [HandoverController::class, 'acknowledge'])->whereUuid('handover')->middleware('throttle:60,1')->name('handovers.acknowledge');
        Route::post('handovers/{handover}/paper', [HandoverController::class, 'paper'])->whereUuid('handover')->name('handovers.paper');
        Route::get('handovers/{handover}/pdf', [HandoverController::class, 'pdf'])->whereUuid('handover')->middleware('throttle:30,1')->name('handovers.pdf');
        Route::post('replacements', [HandoverController::class, 'storeReplacement'])->middleware('throttle:60,1')->name('replacements.store');
        Route::post('replacements/{replacement}/permanent', [HandoverController::class, 'permanent'])->whereUuid('replacement')->name('replacements.permanent');
        Route::post('replacements/{replacement}/resolve', [HandoverController::class, 'resolve'])->whereUuid('replacement')->name('replacements.resolve');
        // Acceptable-use and asset policies (ADR-0039 phase A3): AssetPolicies decides who may.
        Route::get('asset-policies', [AssetPolicyController::class, 'index'])->name('asset-policies.index');
        Route::post('asset-policies', [AssetPolicyController::class, 'store'])->name('asset-policies.store');
        Route::get('asset-policies/{policy}', [AssetPolicyController::class, 'show'])->whereUuid('policy')->name('asset-policies.show');
        Route::put('asset-policies/{policy}', [AssetPolicyController::class, 'update'])->whereUuid('policy')->name('asset-policies.update');
        Route::put('asset-policies/{policy}/draft', [AssetPolicyController::class, 'draft'])->whereUuid('policy')->name('asset-policies.draft');
        Route::post('asset-policies/{policy}/publish', [AssetPolicyController::class, 'publish'])->whereUuid('policy')->name('asset-policies.publish');
        Route::post('asset-policies/{policy}/archive', [AssetPolicyController::class, 'archive'])->whereUuid('policy')->name('asset-policies.archive');
        Route::post('asset-policies/{policy}/acknowledge', [AssetPolicyController::class, 'acknowledge'])->whereUuid('policy')->middleware('throttle:30,1')->name('asset-policies.acknowledge');
        Route::post('asset-policies/{policy}/paper', [AssetPolicyController::class, 'recordPaper'])->whereUuid('policy')->name('asset-policies.paper');

        Route::get('transfers', [AccountabilityController::class, 'transfers'])->name('transfers.index');
        Route::post('resources/{resource}/transfers', [AccountabilityController::class, 'requestTransfer'])->middleware('throttle:60,1')->name('resources.transfers.store');
        Route::post('transfers/{transfer}/{decision}', [AccountabilityController::class, 'decideTransfer'])->whereUuid('transfer')->whereIn('decision', ['approve', 'reject'])->name('transfers.decide');
        Route::post('transfers/dispatch', [AccountabilityController::class, 'dispatchTransfers'])->middleware('throttle:30,1')->name('transfers.dispatch');
        Route::post('transfers/batch', [AccountabilityController::class, 'requestTransfers'])->middleware('throttle:30,1')->name('transfers.batch');
        Route::post('transfers/{transfer}/resolve', [AccountabilityController::class, 'resolveTransfer'])->whereUuid('transfer')->name('transfers.resolve');
        Route::post('transfers/{transfer}/receive', [AccountabilityController::class, 'receiveTransfer'])->whereUuid('transfer')->name('transfers.receive');
        Route::post('transfers/{transfer}/cancel', [AccountabilityController::class, 'cancelTransfer'])->whereUuid('transfer')->name('transfers.cancel');
        Route::post('resources/{resource}/disposals', [AccountabilityController::class, 'requestDisposal'])->name('resources.disposals.store');
        Route::post('disposals/{disposal}/{decision}', [AccountabilityController::class, 'decideDisposal'])->whereUuid('disposal')->whereIn('decision', ['approve', 'reject'])->name('disposals.decide');
        Route::post('disposals/{disposal}/complete', [AccountabilityController::class, 'completeDisposal'])->whereUuid('disposal')->name('disposals.complete');
        Route::post('disposals/{disposal}/cancel', [AccountabilityController::class, 'cancelDisposal'])->whereUuid('disposal')->name('disposals.cancel');
        Route::get('verifications', [AccountabilityController::class, 'verifications'])->name('verifications.index');
        Route::post('verifications', [AccountabilityController::class, 'startVerification'])->name('verifications.store');
        Route::get('verifications/{verification}', [AccountabilityController::class, 'verification'])->whereUuid('verification')->name('verifications.show');
        Route::post('verifications/{verification}/items/{item}', [AccountabilityController::class, 'checkItem'])->whereUuid(['verification', 'item'])->name('verifications.items.check');
        Route::get('verifications/{verification}/items/{item}/photo', [AccountabilityController::class, 'itemPhoto'])->whereUuid(['verification', 'item'])->name('verifications.items.photo');
        Route::post('verifications/{verification}/found', [AccountabilityController::class, 'addFound'])->whereUuid('verification')->name('verifications.found');
        Route::post('verifications/{verification}/close', [AccountabilityController::class, 'closeVerification'])->whereUuid('verification')->name('verifications.close');
        // ADR-0039 C3: scans with duplicate detection; discrepancies approved by someone else.
        Route::post('verifications/{verification}/scan', [AccountabilityController::class, 'scanVerification'])->whereUuid('verification')->middleware('throttle:240,1')->name('verifications.scan');
        Route::post('verifications/{verification}/items/{item}/{decision}', [AccountabilityController::class, 'resolveDiscrepancy'])
            ->whereUuid(['verification', 'item'])->whereIn('decision', ['approve', 'reject'])->name('verifications.items.resolve');
        Route::put('resource-files/{file}/document', [AccountabilityController::class, 'describeDocument'])->name('resources.files.document');
        Route::post('resources/{resource}/expenses', [AccountabilityController::class, 'storeExpense'])->name('resources.expenses.store');
        Route::delete('asset-expenses/{expense}', [AccountabilityController::class, 'destroyExpense'])->whereUuid('expense')->name('resources.expenses.destroy');
        Route::get('labels', [AccountabilityController::class, 'labels'])->name('resources.labels');
        Route::get('scan', [AccountabilityController::class, 'scanner'])->name('resources.scan');
        Route::get('scan/lookup', [AccountabilityController::class, 'lookup'])->middleware('throttle:120,1')->name('resources.scan.lookup');
        Route::post('resources/{resource}/label', [AccountabilityController::class, 'replaceLabel'])->name('resources.label.replace');
        // A scanned QR label: signed in, inside this workspace, then the asset page's own checks.
        Route::get('a/{token}', [AccountabilityController::class, 'scan'])->where('token', '[A-Za-z0-9]{24,40}')->middleware('throttle:60,1')->name('scan');
        Route::get('reports/costs', [AccountabilityController::class, 'costs'])->name('reports.costs');
        Route::get('reports/rentals', [RentalController::class, 'report'])->name('reports.rentals');
        // ADR-0036 phase 5: requests, reservations, usage, returns, availability. BookingReports checks reach.
        Route::get('reports/bookings', [BookingReportController::class, 'index'])->name('reports.bookings');
        Route::get('reports/bookings/{section}.{format}', [BookingReportController::class, 'export'])
            ->where(['section' => 'requests|reservations|usage|returns|availability', 'format' => 'csv|pdf'])
            ->middleware(['can:assets.reports.export', 'throttle:10,1'])->name('reports.bookings.export');

        // Rentals and hire (ADR-0035), operational only: Rentals checks who may do what.
        Route::get('rentals', [RentalController::class, 'index'])->name('rentals.index');
        Route::get('rentals/new', [RentalController::class, 'create'])->name('rentals.create');
        Route::post('rentals', [RentalController::class, 'store'])->middleware('throttle:60,1')->name('rentals.store');
        Route::get('rentals/{rental}', [RentalController::class, 'show'])->whereUuid('rental')->name('rentals.show');
        Route::get('rentals/{rental}/edit', [RentalController::class, 'edit'])->whereUuid('rental')->name('rentals.edit');
        Route::put('rentals/{rental}', [RentalController::class, 'update'])->whereUuid('rental')->name('rentals.update');
        Route::post('rentals/{rental}/reserve', [RentalController::class, 'reserve'])->whereUuid('rental')->name('rentals.reserve');
        Route::post('rentals/{rental}/cancel', [RentalController::class, 'cancel'])->whereUuid('rental')->name('rentals.cancel');
        Route::post('rentals/{rental}/extend', [RentalController::class, 'extend'])->whereUuid('rental')->name('rentals.extend');
        Route::post('rentals/{rental}/files', [RentalController::class, 'upload'])->whereUuid('rental')->middleware('throttle:30,1')->name('rentals.files.store');
        Route::delete('rental-files/{file}', [RentalController::class, 'removeFile'])->name('rentals.files.destroy');
        Route::post('rentals/{rental}/items/{item}/handover', [RentalController::class, 'handover'])->whereUuid(['rental', 'item'])->name('rentals.items.handover');
        Route::post('rentals/{rental}/items/{item}/return', [RentalController::class, 'receive'])->whereUuid(['rental', 'item'])->name('rentals.items.return');
        Route::post('rentals/{rental}/items/{item}/verify', [RentalController::class, 'verify'])->whereUuid(['rental', 'item'])->name('rentals.items.verify');
        Route::post('rentals/{rental}/items/{item}/issues', [RentalController::class, 'reportIssue'])->whereUuid(['rental', 'item'])->name('rentals.items.issues');
        Route::post('rentals/{rental}/close', [RentalController::class, 'close'])->whereUuid('rental')->name('rentals.close');
        Route::post('rental-parties', [RentalController::class, 'storeParty'])->name('rentals.parties.store');
        Route::put('rental-parties/{party}', [RentalController::class, 'updateParty'])->whereUuid('party')->name('rentals.parties.update');
        Route::post('rental-parties/{party}/active', [RentalController::class, 'partyActive'])->whereUuid('party')->name('rentals.parties.active');

        // Scheduled log sheets: everyone sees the expected entries they reach; managers set schedules.
        Route::get('schedules', [ScheduleController::class, 'index'])->name('schedules.index');
        Route::middleware('can:assets.manage')->group(function () {
            Route::post('sheets/{sheet}/schedules', [ScheduleController::class, 'store'])->name('schedules.store');
            Route::put('schedules/{schedule}', [ScheduleController::class, 'update'])->name('schedules.update');
            Route::post('schedules/{schedule}/pause', [ScheduleController::class, 'pause'])->name('schedules.pause');
            Route::post('schedules/{schedule}/resume', [ScheduleController::class, 'resume'])->name('schedules.resume');
            Route::post('schedules/{schedule}/end', [ScheduleController::class, 'end'])->name('schedules.end');
            Route::post('occurrences/{occurrence}/excuse', [ScheduleController::class, 'excuse'])->name('occurrences.excuse');
        });

        // ADR-0037: who log sheets are for, and logbook categories; kept by Logbook managers.
        Route::middleware('can:assets.manage')->group(function () {
            Route::get('assignments', [AssignmentController::class, 'index'])->name('assignments.index');
            Route::post('sheets/{sheet}/assignments', [AssignmentController::class, 'store'])->whereUuid('sheet')->name('assignments.store');
            Route::post('assignments/{assignment}/end', [AssignmentController::class, 'end'])->whereUuid('assignment')->name('assignments.end');
            Route::post('categories', [AssignmentController::class, 'storeCategory'])->name('categories.store');
            Route::put('categories/{category}', [AssignmentController::class, 'updateCategory'])->whereUuid('category')->name('categories.update');
        });

        // Notifications: one's own only.
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/recent', [NotificationController::class, 'recent'])->name('notifications.recent');
        Route::get('notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
        Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::put('notifications/settings', [NotificationController::class, 'settings'])->name('notifications.settings');

        // Planned trips (ADR-0032): managers plan and cancel; drivers see and start their own.
        Route::get('trips', [DispatchController::class, 'index'])->name('trips.index');
        Route::middleware('can:assets.manage')->group(function () {
            Route::post('trips', [DispatchController::class, 'store'])->name('trips.store');
            Route::post('trips/{dispatch}/cancel', [DispatchController::class, 'cancel'])->whereUuid('dispatch')->name('trips.cancel');
        });

        // Shifts (ADR-0030): read by everyone, kept by managers.
        Route::get('shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::middleware('can:assets.manage')->group(function () {
            Route::post('shifts', [ShiftController::class, 'store'])->name('shifts.store');
            Route::put('shifts/{shift}', [ShiftController::class, 'update'])->whereUuid('shift')->name('shifts.update');
        });

        // Resources and locations: read by everyone, kept by managers. ADR-0031: registered
        // from asset templates, linked to the log sheets that record them.
        Route::get('resources', [ResourceController::class, 'index'])->name('resources.index');
        // ADR-0036: booking rules (checked in BookingPolicies) and an asset's holds over a period.
        Route::get('resources/booking-rules', [BookingPolicyController::class, 'index'])->name('resources.booking.index');
        Route::put('resources/categories/{category}/booking', [BookingPolicyController::class, 'updateCategory'])->whereUuid('category')->name('resources.categories.booking.update');
        Route::delete('resources/categories/{category}/booking', [BookingPolicyController::class, 'destroyCategory'])->whereUuid('category')->name('resources.categories.booking.destroy');
        Route::put('resources/{resource}/booking', [BookingPolicyController::class, 'updateAsset'])->whereUuid('resource')->name('resources.booking.update');
        Route::delete('resources/{resource}/booking', [BookingPolicyController::class, 'destroyAsset'])->whereUuid('resource')->name('resources.booking.destroy');
        Route::get('resources/{resource}/availability', [BookingPolicyController::class, 'availability'])->whereUuid('resource')->name('resources.availability');
        Route::get('resources/templates', [ResourceController::class, 'templates'])->name('resources.templates');
        Route::get('resources/calendar', [AssetRequestController::class, 'calendar'])->name('resources.calendar');
        // ADR-0036 phase 2: asset requests, approval, allocation, extensions (rules in AssetRequests).
        Route::get('requests', [AssetRequestController::class, 'index'])->name('requests.index');
        Route::get('requests/create', [AssetRequestController::class, 'create'])->name('requests.create');
        Route::post('requests', [AssetRequestController::class, 'store'])->middleware('throttle:60,1')->name('requests.store');
        Route::get('requests/{id}', [AssetRequestController::class, 'show'])->whereUuid('id')->name('requests.show');
        Route::get('requests/{id}/edit', [AssetRequestController::class, 'edit'])->whereUuid('id')->name('requests.edit');
        Route::put('requests/{id}', [AssetRequestController::class, 'update'])->whereUuid('id')->name('requests.update');
        foreach (['submit', 'review', 'approve', 'reject', 'cancel'] as $action) {
            Route::post("requests/{id}/{$action}", [AssetRequestController::class, $action])->whereUuid('id')->name("requests.{$action}");
        }
        Route::post('requests/{id}/info', [AssetRequestController::class, 'askInfo'])->whereUuid('id')->name('requests.info');
        Route::post('requests/{id}/lines/{line}/allocate', [AssetRequestController::class, 'allocate'])->whereUuid(['id', 'line'])->name('requests.allocate');
        Route::post('allocations/{allocation}/trip', [AssetRequestController::class, 'planTrip'])->whereUuid('allocation')->name('allocations.trip');
        foreach (['replace', 'release', 'finish', 'extend'] as $action) {
            Route::post("allocations/{allocation}/{$action}", [AssetRequestController::class, $action])->whereUuid('allocation')->name("allocations.{$action}");
        }
        // ADR-0036 phase 3: check-out and check-in (rules in AssetCheckouts).
        Route::get('checkouts', [CheckoutController::class, 'index'])->name('checkouts.index');
        Route::post('allocations/{allocation}/checkout', [CheckoutController::class, 'release'])->whereUuid('allocation')->middleware('throttle:60,1')->name('allocations.checkout');
        foreach (['confirm', 'decline', 'receive'] as $action) {
            Route::post("checkouts/{checkout}/{$action}", [CheckoutController::class, $action])->whereUuid('checkout')->name("checkouts.{$action}");
        }
        Route::post('extensions/{extension}/decide', [AssetRequestController::class, 'decideExtension'])->whereUuid('extension')->name('extensions.decide');
        Route::get('resources/{resource}', [ResourceController::class, 'show'])->whereUuid('resource')->name('resources.show');
        // ADR-0033: asset managers (or logbook managers) keep assets; making log sheets from a starter stays with logbook managers.
        Route::post('resources/{resource}/starter', [ResourceController::class, 'fromStarter'])->whereUuid('resource')->middleware('can:assets.manage')->name('resources.starter');
        Route::post('resources/{resource}/package', [ResourceController::class, 'applyPackage'])->whereUuid('resource')->middleware('can:assets.manage')->name('resources.package');
        Route::middleware('can:manage-assets')->group(function () {
            Route::get('resources/create', [ResourceController::class, 'create'])->name('resources.create');
            Route::get('resources/{resource}/edit', [ResourceController::class, 'edit'])->whereUuid('resource')->name('resources.edit');
            Route::post('resources/{resource}/sheets', [ResourceController::class, 'link'])->whereUuid('resource')->name('resources.sheets.store');
            Route::delete('resources/{resource}/sheets/{sheet}', [ResourceController::class, 'unlink'])->whereUuid(['resource', 'sheet'])->name('resources.sheets.destroy');
            Route::post('sheets/{sheet}/resources', [ResourceController::class, 'linkFromSheet'])->whereUuid('sheet')->name('sheets.resources.store');
            Route::delete('sheets/{sheet}/resources/{resource}', [ResourceController::class, 'unlinkFromSheet'])->whereUuid(['sheet', 'resource'])->name('sheets.resources.destroy');
            Route::post('resources/templates', [ResourceController::class, 'storeTemplate'])->name('resources.templates.store');
            Route::post('resources/categories', [ResourceController::class, 'storeCategory'])->name('resources.categories.store');
            // ADR-0040 O2: categories and subcategories with their specification fields.
            Route::get('resources/classification', [ClassificationController::class, 'index'])->name('resources.classification');
            Route::put('resources/categories/{category}/fields', [ClassificationController::class, 'updateCategoryFields'])->whereUuid('category')->name('resources.categories.fields');
            Route::post('resources/subcategories', [ClassificationController::class, 'storeSubcategory'])->name('resources.subcategories.store');
            Route::put('resources/subcategories/{subcategory}', [ClassificationController::class, 'updateSubcategory'])->whereUuid('subcategory')->name('resources.subcategories.update');
            Route::delete('resources/subcategories/{subcategory}', [ClassificationController::class, 'destroySubcategory'])->whereUuid('subcategory')->name('resources.subcategories.destroy');
            Route::post('resources/classification/preset', [ClassificationController::class, 'preset'])->name('resources.classification.preset');
            Route::put('resources/categories/{category}', [ResourceController::class, 'updateCategory'])->whereUuid('category')->name('resources.categories.update');
            Route::put('resources/templates/{template}', [ResourceController::class, 'updateTemplate'])->whereUuid('template')->name('resources.templates.update');
            Route::post('resources', [ResourceController::class, 'store'])->name('resources.store');
            Route::put('resources/{resource}', [ResourceController::class, 'update'])->name('resources.update');
            Route::post('resources/{resource}/fuel-rates', [ResourceController::class, 'storeRate'])->whereUuid('resource')->name('resources.fuel-rates.store');
            Route::post('resources/{resource}/meter-events', [ResourceController::class, 'storeMeterEvent'])->whereUuid('resource')->name('resources.meter-events.store');
            // ADR-0033: operational status, photos and documents.
            Route::put('resources/{resource}/lifecycle', [ResourceController::class, 'lifecycle'])->whereUuid('resource')->name('resources.lifecycle');
            Route::post('resources/{resource}/custodian', [ResourceController::class, 'custodian'])->whereUuid('resource')->name('resources.custodian');
            // ADR-0039 C1: serial review and loss.
            Route::post('resources/{resource}/serial-review', [ResourceController::class, 'reviewSerial'])->whereUuid('resource')->name('resources.serial-review');
            Route::post('resources/{resource}/lost', [ResourceController::class, 'reportLost'])->whereUuid('resource')->name('resources.lost');
            Route::post('resources/{resource}/found', [ResourceController::class, 'found'])->whereUuid('resource')->name('resources.found');
            Route::put('resources/{resource}/operational-status', [ResourceController::class, 'changeStatus'])->whereUuid('resource')->name('resources.operational-status');
            Route::post('resources/{resource}/files', [ResourceController::class, 'upload'])->whereUuid('resource')->middleware('throttle:30,1')->name('resources.files.store');
            Route::delete('resource-files/{file}', [ResourceController::class, 'removeFile'])->whereUuid('file')->name('resources.files.destroy');
            Route::post('resources/{resource}/assignments', [ResourceController::class, 'assign'])->whereUuid('resource')->name('resources.assignments.store');
            Route::post('resources/{resource}/assignments/{assignment}/end', [ResourceController::class, 'endAssignment'])->whereUuid(['resource', 'assignment'])->name('resources.assignments.end');
            Route::post('locations', [ResourceController::class, 'storeLocation'])->name('locations.store');
            Route::put('locations/{location}', [ResourceController::class, 'updateLocation'])->name('locations.update');
        });

        // Routes (GPS, ADR-0028): own routes for everyone; others' with assets.tracks.view.
        Route::get('routes', [TrackController::class, 'index'])->name('tracks.index');
        Route::get('routes/{track}', [TrackController::class, 'show'])->whereUuid('track')->name('tracks.show');
        Route::get('routes/{track}/gpx', [TrackController::class, 'export'])->whereUuid('track')->name('tracks.export');
        Route::delete('routes/{track}', [TrackController::class, 'destroy'])->whereUuid('track')->middleware('can:assets.manage')->name('tracks.destroy');
        // Coming soon (ADR-0028 phases 2 and 3): pages only.
        Route::get('coming-soon/{page}', [TrackController::class, 'comingSoon'])->whereIn('page', ['gps-devices', 'fleet'])->name('coming-soon');

        Route::get('audit', AuditController::class)->middleware('can:assets.audit.view')->name('audit.index');
    });
