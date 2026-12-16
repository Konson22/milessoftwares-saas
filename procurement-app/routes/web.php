<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CommitteeController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FrameworkController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\PoolController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RequisitionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SourcingController;
use App\Http\Controllers\SourcingRoundsController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierDocumentController;
use App\Http\Controllers\SupplierPortalController;
use App\Http\Middleware\RememberMember;
use App\Http\Middleware\SupplierSession;
use Illuminate\Support\Facades\Route;
use Miles\PlatformClient\Money\EntryCurrencyController;
use Miles\PlatformClient\PlatformConfig;

/*
|--------------------------------------------------------------------------
| Tatook Procurement (ADR-0023)
|--------------------------------------------------------------------------
|
| Served at {workspace}/procurement. The "platform" middleware resolves the
| workspace from the host and requires a signed-in member whose platform
| access allows Procurement (an unentitled workspace answers 404). Each
| route checks its catalog permission; the domain (App\Procurement) checks
| state, separation of duties and what the member reaches (404 outside).
|
*/

// Not connected yet (fresh checkout, no .env): boot without product routes.
if (! app(PlatformConfig::class)->configured()) {
    return;
}

Route::prefix(app(PlatformConfig::class)->path())
    ->middleware(['web', 'platform', RememberMember::class])
    ->group(function () {
        Route::get('/', HomeController::class)->name('home');
        Route::get('approvals', ApprovalController::class)->name('approvals.index');
        // ADR-0041: the member's own notifications.
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/{notification}/open', [NotificationController::class, 'open'])->whereUuid('notification')->name('notifications.open');
        Route::post('notifications/read', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::put('notifications/settings', [NotificationController::class, 'settings'])->name('notifications.settings');

        // Requisitions: requesters reach their own (App\Procurement\Access).
        Route::get('requisitions', [RequisitionController::class, 'index'])->name('requisitions.index');
        Route::get('requisitions/{requisition}', [RequisitionController::class, 'show'])->whereUuid('requisition')->name('requisitions.show');
        Route::middleware('can:procurement.requisitions.create')->group(function () {
            Route::get('requisitions/create', [RequisitionController::class, 'create'])->name('requisitions.create');
            Route::post('requisitions', [RequisitionController::class, 'store'])->name('requisitions.store');
            Route::get('requisitions/{requisition}/edit', [RequisitionController::class, 'edit'])->name('requisitions.edit');
            Route::put('requisitions/{requisition}', [RequisitionController::class, 'update'])->name('requisitions.update');
            Route::post('requisitions/{requisition}/submit', [RequisitionController::class, 'submit'])->name('requisitions.submit');
            Route::post('requisitions/{requisition}/amend', [RequisitionController::class, 'amend'])->name('requisitions.amend');
        });
        Route::post('requisitions/{requisition}/cancel', [RequisitionController::class, 'cancel'])->name('requisitions.cancel');
        Route::post('requisitions/{requisition}/decide', [RequisitionController::class, 'decide'])->middleware('can:procurement.requisitions.approve')->name('requisitions.decide');

        // Plans
        Route::middleware('can:procurement.view')->group(function () {
            Route::get('plans', [PlanController::class, 'index'])->name('plans.index');
            Route::get('plans/{plan}', [PlanController::class, 'show'])->name('plans.show');
        });
        Route::middleware('can:procurement.plans.manage')->group(function () {
            Route::post('plans', [PlanController::class, 'store'])->name('plans.store');
            Route::put('plans/{plan}', [PlanController::class, 'update'])->name('plans.update');
            Route::post('plans/{plan}/items/{item?}', [PlanController::class, 'storeItem'])->name('plans.items.save');
            Route::delete('plans/{plan}/items/{item}', [PlanController::class, 'destroyItem'])->name('plans.items.destroy');
            Route::post('plans/{plan}/submit', [PlanController::class, 'submit'])->name('plans.submit');
            Route::post('plans/{plan}/revise', [PlanController::class, 'revise'])->name('plans.revise');
            Route::post('plans/{plan}/close', [PlanController::class, 'close'])->name('plans.close');
        });
        Route::post('plans/{plan}/decide', [PlanController::class, 'decide'])->middleware('can:procurement.plans.approve')->name('plans.decide');

        // Suppliers
        Route::middleware('can:procurement.view')->group(function () {
            Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
            // ADR-0041 D7: the organization's category tree.
            Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
            // ADR-0041 D8: compliance documents asked of suppliers, and what is expiring.
            Route::get('supplier-documents', [SupplierDocumentController::class, 'index'])->name('supplier-documents.index');
            Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->name('suppliers.show');
        });
        Route::middleware('can:procurement.suppliers.manage')->group(function () {
            Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
            Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
            Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
            Route::post('supplier-documents/types', [SupplierDocumentController::class, 'storeType'])->name('supplier-documents.types.store');
            Route::put('supplier-documents/types/{type}', [SupplierDocumentController::class, 'updateType'])->name('supplier-documents.types.update');
            Route::post('supplier-documents/standard', [SupplierDocumentController::class, 'standard'])->name('supplier-documents.standard');
            Route::post('suppliers/{supplier}/compliance', [SupplierDocumentController::class, 'upload'])->middleware('throttle:30,1')->name('suppliers.compliance.store');
            Route::post('supplier-documents/{document}/verify', [SupplierDocumentController::class, 'verify'])->name('supplier-documents.verify');
            Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
            Route::post('suppliers/{supplier}/status', [SupplierController::class, 'status'])->name('suppliers.status');
            // ADR-0044: portal access and qualification.
            Route::post('suppliers/{supplier}/contacts', [SupplierController::class, 'inviteContact'])->middleware('throttle:30,1')->name('suppliers.contacts.store');
            Route::post('suppliers/{supplier}/contacts/{contact}/revoke', [SupplierController::class, 'revokeContact'])->whereUuid('contact')->name('suppliers.contacts.revoke');
            Route::post('suppliers/{supplier}/qualification', [SupplierController::class, 'qualification'])->name('suppliers.qualification');
            // ADR-0044 Phase 5: dynamic supplier pools.
            Route::post('pools', [PoolController::class, 'store'])->name('pools.store');
            Route::put('pools/{pool}', [PoolController::class, 'update'])->name('pools.update');
            Route::post('pools/{pool}/members', [PoolController::class, 'addMember'])->name('pools.members.store');
            Route::post('pools/{pool}/members/{member}/decide', [PoolController::class, 'decide'])->whereUuid('member')->name('pools.members.decide');
        });
        Route::middleware('can:procurement.view')->group(function () {
            Route::get('pools', [PoolController::class, 'index'])->name('pools.index');
            Route::get('pools/{pool}', [PoolController::class, 'show'])->name('pools.show');
            // ADR-0044 Phase 6: framework agreements and recurring demand.
            Route::get('frameworks', [FrameworkController::class, 'index'])->name('frameworks.index');
            Route::get('frameworks/{agreement}', [FrameworkController::class, 'show'])->name('frameworks.show');
        });
        Route::middleware('can:procurement.sourcing.manage')->group(function () {
            Route::post('frameworks', [FrameworkController::class, 'store'])->name('frameworks.store');
            Route::put('frameworks/{agreement}', [FrameworkController::class, 'update'])->name('frameworks.update');
            Route::post('awards/{award}/framework', [FrameworkController::class, 'fromAward'])->name('frameworks.from-award');
            Route::post('frameworks/{agreement}/activate', [FrameworkController::class, 'activate'])->name('frameworks.activate');
            Route::post('frameworks/{agreement}/terminate', [FrameworkController::class, 'terminate'])->name('frameworks.terminate');
            // ADR-0044 Phases 4–7 on an event.
            Route::post('sourcing/{event}/clarifications', [SourcingRoundsController::class, 'ask'])->name('sourcing.clarifications.store');
            Route::post('sourcing/{event}/clarifications/{clarification}/answer', [SourcingRoundsController::class, 'answer'])->whereUuid('clarification')->name('sourcing.clarifications.answer');
            Route::post('sourcing/{event}/addenda', [SourcingRoundsController::class, 'addendum'])->name('sourcing.addenda.store');
            Route::post('sourcing/{event}/revised-offers', [SourcingRoundsController::class, 'revisedOffers'])->name('sourcing.revised-offers');
            Route::post('sourcing/{event}/requisitions', [SourcingRoundsController::class, 'joinRequisition'])->name('sourcing.requisitions.store');
            Route::put('sourcing/{event}/pool', [SourcingRoundsController::class, 'pool'])->name('sourcing.pool');
            Route::post('sourcing/{event}/auction', [SourcingRoundsController::class, 'scheduleAuction'])->name('sourcing.auction');
            Route::post('sourcing/{event}/auction/cancel', [SourcingRoundsController::class, 'cancelAuction'])->name('sourcing.auction.cancel');
        });
        Route::post('frameworks/{agreement}/orders', [FrameworkController::class, 'callOff'])->middleware('can:procurement.orders.manage')->name('frameworks.call-off');

        // Sourcing, evaluation and awards
        Route::middleware('can:procurement.view')->group(function () {
            Route::get('sourcing', [SourcingController::class, 'index'])->name('sourcing.index');
            Route::get('sourcing/{event}', [SourcingController::class, 'show'])->name('sourcing.show');
            // ADR-0041 D6: evaluation committees, and declarations of conflicts of interest (checked in App\Procurement\Committees).
            Route::get('committees', [CommitteeController::class, 'index'])->name('committees.index');
            // ADR-0041 D10: the procurement policy, readable by everyone working in Procurement.
            Route::get('policy', [PolicyController::class, 'index'])->name('policy.index');
            Route::post('sourcing/{event}/declaration', [SourcingController::class, 'declare'])->name('sourcing.declare');
            // ADR-0041: the procurement file, for sourcing managers and auditors (checked in the controller).
            Route::get('sourcing/{event}/package', [SourcingController::class, 'package'])->middleware('throttle:10,1')->name('sourcing.package');
            // Approval of a sourcing event: the rule's step decides who (App\Procurement\Approvals).
            Route::post('sourcing/{event}/decide', [SourcingController::class, 'decide'])->name('sourcing.decide');
        });
        Route::middleware('can:procurement.sourcing.manage')->group(function () {
            Route::post('sourcing', [SourcingController::class, 'store'])->name('sourcing.store');
            Route::put('sourcing/{event}', [SourcingController::class, 'update'])->name('sourcing.update');
            Route::post('sourcing/{event}/invitations', [SourcingController::class, 'invite'])->name('sourcing.invite');
            Route::delete('sourcing/{event}/invitations/{supplier}', [SourcingController::class, 'uninvite'])->name('sourcing.uninvite');
            Route::put('sourcing/{event}/criteria', [SourcingController::class, 'criteria'])->name('sourcing.criteria');
            Route::put('sourcing/{event}/committee', [SourcingController::class, 'committeeUpdate'])->name('sourcing.committee');
            Route::post('committees', [CommitteeController::class, 'store'])->name('committees.store');
            Route::put('committees/{committee}', [CommitteeController::class, 'update'])->name('committees.update');
            Route::post('committees/{committee}/members', [CommitteeController::class, 'setMember'])->name('committees.members.store');
            Route::delete('committees/{committee}/members/{member}', [CommitteeController::class, 'removeMember'])->name('committees.members.destroy');
            Route::post('sourcing/{event}/issue', [SourcingController::class, 'issue'])->name('sourcing.issue');
            Route::post('sourcing/{event}/quotations', [SourcingController::class, 'storeQuotation'])->name('sourcing.quotations.store');
            Route::post('sourcing/{event}/quotations/{quotation}/withdraw', [SourcingController::class, 'withdrawQuotation'])->name('sourcing.quotations.withdraw');
            Route::post('sourcing/{event}/close', [SourcingController::class, 'close'])->name('sourcing.close');
            Route::post('sourcing/{event}/evaluation', [SourcingController::class, 'startEvaluation'])->name('sourcing.evaluation');
            Route::post('sourcing/{event}/award', [SourcingController::class, 'recommend'])->name('sourcing.award');
            Route::post('sourcing/{event}/awards/{award}/withdraw', [SourcingController::class, 'withdrawAward'])->name('sourcing.awards.withdraw');
            Route::post('sourcing/{event}/cancel', [SourcingController::class, 'cancel'])->name('sourcing.cancel');
        });
        Route::post('sourcing/{event}/quotations/{quotation}/evaluate', [SourcingController::class, 'evaluate'])->middleware('can:procurement.evaluate')->name('sourcing.quotations.evaluate');
        Route::post('sourcing/{event}/awards/{award}/decide', [SourcingController::class, 'decideAward'])->middleware('can:procurement.awards.approve')->name('sourcing.awards.decide');
        // ADR-0041 D4: sealed bids are opened by someone authorized for it, and recorded.
        Route::post('sourcing/{event}/open-bids', [SourcingController::class, 'openBids'])->middleware('can:procurement.bids.open')->name('sourcing.open-bids');

        // Purchase orders, receiving and supplier invoices
        Route::middleware('can:procurement.view')->group(function () {
            Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
            Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
            Route::get('orders/{order}/print', [OrderController::class, 'print'])->name('orders.print');
            Route::get('receiving', [OrderController::class, 'receiving'])->name('receiving.index');
        });
        Route::middleware('can:procurement.orders.manage')->group(function () {
            Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
            Route::post('awards/{award}/order', [OrderController::class, 'fromAward'])->name('orders.from-award');
            Route::put('orders/{order}', [OrderController::class, 'update'])->name('orders.update');
            Route::post('orders/{order}/submit', [OrderController::class, 'submit'])->name('orders.submit');
            Route::post('orders/{order}/issue', [OrderController::class, 'issue'])->name('orders.issue');
            Route::post('orders/{order}/amend', [OrderController::class, 'amend'])->name('orders.amend');
            Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
            Route::post('orders/{order}/close', [OrderController::class, 'close'])->name('orders.close');
        });
        Route::post('orders/{order}/decide', [OrderController::class, 'decide'])->middleware('can:procurement.orders.approve')->name('orders.decide');
        Route::post('orders/{order}/receipts', [OrderController::class, 'receive'])->middleware('can:procurement.receive')->name('orders.receive');
        Route::middleware('can:procurement.invoices.manage')->group(function () {
            Route::post('orders/{order}/invoices', [OrderController::class, 'storeInvoice'])->name('orders.invoices.store');
            Route::post('invoices/{invoice}/void', [OrderController::class, 'voidInvoice'])->name('invoices.void');
            Route::post('invoices/{invoice}/paid', [OrderController::class, 'paidInvoice'])->name('invoices.paid');
        });

        // Documents on any record the member can open
        Route::post('documents/{type}/{id}', [DocumentController::class, 'store'])->whereUuid('id')->name('documents.store');
        Route::get('documents/{document}', [DocumentController::class, 'download'])->name('documents.download');

        // Reports, settings and audit
        Route::middleware('can:procurement.reports.view')->group(function () {
            Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
            Route::get('reports/orders.csv', [ReportController::class, 'export'])->name('reports.export');
            Route::get('reports/sourcing.csv', [ReportController::class, 'exportEvents'])->name('reports.export-events');
        });
        Route::middleware('can:procurement.settings.manage')->prefix('settings')->name('settings.')->group(function () {
            Route::get('/', [SettingsController::class, 'show'])->name('show');
            Route::put('/', [SettingsController::class, 'update'])->name('update');
            Route::post('rules/{rule?}', [SettingsController::class, 'saveRule'])->name('rules.save');
            Route::post('currencies', [EntryCurrencyController::class, 'store'])->name('currencies.store');
            Route::delete('currencies/{code}', [EntryCurrencyController::class, 'destroy'])->where('code', '[A-Za-z]{3}')->name('currencies.destroy');
        });
        Route::middleware('can:procurement.settings.manage')->group(function () {
            Route::post('policy/profiles', [PolicyController::class, 'store'])->name('policy.profiles.store');
            Route::put('policy/profiles/{profile}', [PolicyController::class, 'update'])->name('policy.profiles.update');
        });
        Route::get('audit', AuditController::class)->middleware('can:procurement.audit.view')->name('audit.index');
    });

/*
| The supplier portal (ADR-0044): people acting for suppliers, signed in
| with their Central account on the "supplier" guard. Workspace membership
| plays no part; SupplierSession decides who acts for which company.
*/
Route::prefix(app(PlatformConfig::class)->path().'/supplier')->name('supplier.')
    ->middleware(['web', 'platform.tenant'])
    ->group(function () {
        Route::get('login', [SupplierPortalController::class, 'login'])->middleware('throttle:20,1')->name('login');
        Route::get('signed-in', [SupplierPortalController::class, 'signedIn'])->name('signed-in');
        Route::get('join/{token}', [SupplierPortalController::class, 'join'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:20,1')->name('join');
        Route::post('logout', [SupplierPortalController::class, 'logout'])->name('logout');

        Route::middleware(SupplierSession::class.':any')->group(function () {
            Route::get('/', [SupplierPortalController::class, 'home'])->name('home');
            Route::post('register', [SupplierPortalController::class, 'register'])->middleware('throttle:10,1')->name('register');
        });
        Route::middleware(SupplierSession::class)->group(function () {
            Route::post('switch', [SupplierPortalController::class, 'switch'])->name('switch');
            Route::get('company', [SupplierPortalController::class, 'company'])->name('company');
            Route::put('company', [SupplierPortalController::class, 'updateCompany'])->name('company.update');
            Route::post('company/declarations', [SupplierPortalController::class, 'declarations'])->name('company.declarations');
            Route::post('company/documents', [SupplierPortalController::class, 'uploadDocument'])->middleware('throttle:30,1')->name('company.documents');
            Route::post('company/qualification', [SupplierPortalController::class, 'requestQualification'])->name('company.qualification');
            Route::post('company/contacts', [SupplierPortalController::class, 'inviteContact'])->middleware('throttle:20,1')->name('company.contacts.store');
            Route::post('company/contacts/{contact}/revoke', [SupplierPortalController::class, 'revokeContact'])->whereUuid('contact')->name('company.contacts.revoke');
            Route::get('events/{event}', [SupplierPortalController::class, 'event'])->whereUuid('event')->name('events.show');
            Route::post('events/{event}/quotation', [SupplierPortalController::class, 'submitQuotation'])->whereUuid('event')->middleware('throttle:30,1')->name('events.quotation');
            Route::post('events/{event}/quotation/withdraw', [SupplierPortalController::class, 'withdrawQuotation'])->whereUuid('event')->name('events.quotation.withdraw');
            Route::post('events/{event}/quotation/files', [SupplierPortalController::class, 'uploadQuotationFile'])->whereUuid('event')->middleware('throttle:30,1')->name('events.quotation.files');
            Route::post('events/{event}/questions', [SupplierPortalController::class, 'ask'])->whereUuid('event')->middleware('throttle:20,1')->name('events.questions');
            Route::post('events/{event}/bids', [SupplierPortalController::class, 'bid'])->whereUuid('event')->middleware('throttle:60,1')->name('events.bids');
            Route::get('files/{document}', [SupplierPortalController::class, 'download'])->whereUuid('document')->name('files');
            Route::get('orders/{order}', [SupplierPortalController::class, 'order'])->whereUuid('order')->name('orders.show');
            Route::post('orders/{order}/acknowledge', [SupplierPortalController::class, 'acknowledge'])->whereUuid('order')->name('orders.acknowledge');
            Route::get('pools', [SupplierPortalController::class, 'pools'])->name('pools');
            Route::post('pools/{pool}/apply', [SupplierPortalController::class, 'applyToPool'])->whereUuid('pool')->name('pools.apply');
            Route::post('pools/{pool}/withdraw', [SupplierPortalController::class, 'withdrawFromPool'])->whereUuid('pool')->name('pools.withdraw');
        });
    });
