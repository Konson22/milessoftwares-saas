<?php

use App\Finance\ApprovalLevels;
use App\Finance\Attachments;
use App\Finance\BillApprovals;
use App\Finance\BudgetApprovals;
use App\Finance\Currencies;
use App\Finance\FixedAssets;
use App\Finance\Grants;
use App\Finance\JournalApprovals;
use App\Finance\PaymentRequests;
use App\Finance\Reconciliation;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdvanceController;
use App\Http\Controllers\ApprovalRulesController;
use App\Http\Controllers\AssetCategoryController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\BankingController;
use App\Http\Controllers\BankRuleController;
use App\Http\Controllers\BankStatementController;
use App\Http\Controllers\BillApprovalController;
use App\Http\Controllers\BillController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\BudgetTemplateController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\CustomerPaymentController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DelegationController;
use App\Http\Controllers\DepreciationController;
use App\Http\Controllers\DimensionController;
use App\Http\Controllers\DocumentRegisterController;
use App\Http\Controllers\DonorLayoutController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\FixedAssetController;
use App\Http\Controllers\GrantController;
use App\Http\Controllers\GrantEligibilityController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\JournalApprovalController;
use App\Http\Controllers\JournalController;
use App\Http\Controllers\OpeningBalanceController;
use App\Http\Controllers\PaymentRequestController;
use App\Http\Controllers\PaymentRunController;
use App\Http\Controllers\Payroll\EmployeeController as PayrollEmployeeController;
use App\Http\Controllers\Payroll\EmployeePayController as PayrollEmployeePayController;
use App\Http\Controllers\Payroll\PayrollAuditController;
use App\Http\Controllers\Payroll\PayrollHomeController;
use App\Http\Controllers\Payroll\PayrollSettingsController;
use App\Http\Controllers\Payroll\RunController as PayrollRunController;
use App\Http\Controllers\PeriodController;
use App\Http\Controllers\PettyCashController;
use App\Http\Controllers\ProjectSpendingController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\RaisedOrderController;
use App\Http\Controllers\RecurringJournalController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StatementNoteController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierPaymentController;
use App\Http\Controllers\TaxCodeController;
use App\Http\Controllers\TaxReturnController;
use App\Http\Controllers\WithholdingController;
use App\Http\Middleware\RequireAnyPermission;
use App\Http\Middleware\RequireFeature;
use Illuminate\Support\Facades\Route;
use Miles\PlatformClient\PlatformConfig;

/*
|--------------------------------------------------------------------------
| Finance
|--------------------------------------------------------------------------
|
| Served at {workspace}/finance: every route here (and every platform-client
| route) carries the path prefix. "platform" resolves the workspace from the
| host and requires a member whose platform access allows Finance. The books
| are the organization's: permissions apply organization-wide.
|
| Products' business events arrive at POST /finance/events (routes/events.php).
|
*/

// Not connected yet (fresh checkout, no .env): boot without product routes.
if (! app(PlatformConfig::class)->configured()) {
    return;
}

Route::prefix(app(PlatformConfig::class)->path())
    ->middleware(['web', 'platform'])
    ->group(function () {
        Route::get('/', HomeController::class)->name('home');

        // The audit trail: read only, for everyone holding audit.view.
        Route::middleware('can:finance.audit.view')->group(function () {
            Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
        });

        // Payroll: a plan feature with permissions of its own (no Finance role holds them).
        Route::prefix('payroll')->as('payroll.')->middleware(RequireFeature::class.':finance.payroll')->group(function () {
            Route::get('/', PayrollHomeController::class)->can('finance.payroll.employees.view')->name('home');

            // People on the payroll (who they are; no pay).
            Route::get('employees', [PayrollEmployeeController::class, 'index'])->can('finance.payroll.employees.view')->name('employees.index');
            Route::get('employees/{employee}', [PayrollEmployeeController::class, 'show'])->whereUuid('employee')->can('finance.payroll.employees.view')->name('employees.show');
            Route::middleware('can:finance.payroll.employees.manage')->group(function () {
                Route::get('employees/create', [PayrollEmployeeController::class, 'create'])->name('employees.create');
                Route::post('employees', [PayrollEmployeeController::class, 'store'])->name('employees.store');
                Route::put('employees/{employee}', [PayrollEmployeeController::class, 'update'])->whereUuid('employee')->name('employees.update');
                Route::put('employees/{employee}/allocation', [PayrollEmployeeController::class, 'allocate'])->whereUuid('employee')->name('employees.allocate');
                Route::post('employees/{employee}/leave', [PayrollEmployeeController::class, 'leave'])->whereUuid('employee')->name('employees.leave');
            });

            // Their pay: organization-wide only.
            Route::middleware('can:finance.payroll.pay.manage')->group(function () {
                Route::post('employees/{employee}/pay', [PayrollEmployeePayController::class, 'storePay'])->whereUuid('employee')->name('employees.pay.store');
                Route::post('employees/{employee}/components', [PayrollEmployeePayController::class, 'storeComponent'])->whereUuid('employee')->name('employees.components.store');
                Route::put('employees/{employee}/components/{assigned}', [PayrollEmployeePayController::class, 'endComponent'])->whereUuid(['employee', 'assigned'])->name('employees.components.end');
                Route::put('employees/{employee}/payment-details', [PayrollEmployeePayController::class, 'updatePaymentDetails'])->whereUuid('employee')->name('employees.payment-details.update');
            });

            // Payroll runs and payslips.
            Route::middleware('can:finance.payroll.pay.view')->group(function () {
                Route::get('runs', [PayrollRunController::class, 'index'])->name('runs.index');
                Route::get('runs/{run}', [PayrollRunController::class, 'show'])->whereUuid('run')->name('runs.show');
                Route::get('runs/{run}/payslips/{payslip}', [PayrollRunController::class, 'payslip'])->whereUuid(['run', 'payslip'])->name('runs.payslip');
                Route::get('runs/{run}/payslips/{payslip}/pdf', [PayrollRunController::class, 'payslipPdf'])->whereUuid(['run', 'payslip'])->name('runs.payslip.pdf');
                Route::get('runs/{run}/payslips.pdf', [PayrollRunController::class, 'payslipsPdf'])->whereUuid('run')->name('runs.payslips.pdf');
                Route::middleware('can:finance.payroll.runs.prepare')->group(function () {
                    Route::post('runs', [PayrollRunController::class, 'store'])->name('runs.store');
                    Route::post('runs/{run}/recalculate', [PayrollRunController::class, 'recalculate'])->whereUuid('run')->name('runs.recalculate');
                    Route::delete('runs/{run}', [PayrollRunController::class, 'destroy'])->whereUuid('run')->name('runs.destroy');
                    Route::post('runs/{run}/adjustments', [PayrollRunController::class, 'storeAdjustment'])->whereUuid('run')->name('runs.adjustments.store');
                    Route::post('runs/{run}/advance-recoveries', [PayrollRunController::class, 'storeAdvanceRecovery'])->whereUuid('run')->name('runs.advance-recoveries.store');
                    Route::delete('runs/{run}/adjustments/{adjustment}', [PayrollRunController::class, 'destroyAdjustment'])->whereUuid(['run', 'adjustment'])->name('runs.adjustments.destroy');
                });
                Route::post('runs/{run}/review', [PayrollRunController::class, 'review'])->whereUuid('run')->can('finance.payroll.runs.review')->name('runs.review');
                Route::post('runs/{run}/approve', [PayrollRunController::class, 'approve'])->whereUuid('run')->can('finance.payroll.runs.approve')->name('runs.approve');
                Route::post('runs/{run}/reverse', [PayrollRunController::class, 'reverse'])->whereUuid('run')->can('finance.payroll.runs.approve')->name('runs.reverse');
                Route::post('runs/{run}/pay', [PayrollRunController::class, 'pay'])->whereUuid('run')->can('finance.payroll.runs.pay')->name('runs.pay');
            });

            // Who did what: runs, pay, payment details and rules. Not part of the books' audit trail.
            Route::get('audit', PayrollAuditController::class)->can('finance.payroll.audit.view')->name('audit');

            // Allowances, deductions, income tax and social security.
            Route::middleware('can:finance.payroll.settings')->group(function () {
                Route::get('settings', [PayrollSettingsController::class, 'index'])->name('settings');
                Route::post('settings/components', [PayrollSettingsController::class, 'storeComponent'])->name('settings.components.store');
                Route::put('settings/components/{component}', [PayrollSettingsController::class, 'updateComponent'])->whereUuid('component')->name('settings.components.update');
                Route::post('settings/rules', [PayrollSettingsController::class, 'storeRule'])->name('settings.rules.store');
                Route::post('settings/rules/{rule}/confirm', [PayrollSettingsController::class, 'confirmRule'])->whereUuid('rule')->name('settings.rules.confirm');
            });
        });

        // Large exports built after the response (App\Finance\ExportJobs): a member sees and downloads their own.
        Route::middleware(RequireAnyPermission::class.':finance.reports.view,finance.data.export')->group(function () {
            Route::get('exports', [ExportController::class, 'index'])->name('exports.index');
            Route::get('exports/{job}/download', [ExportController::class, 'download'])->whereUuid('job')->name('exports.download');
        });
        Route::post('exports/full', [ExportController::class, 'full'])->middleware(['can:finance.data.export', 'throttle:3,60'])->name('exports.full');

        // The complete export: a separate permission, a few downloads an hour.
        Route::middleware('can:finance.data.export')->group(function () {
            Route::get('data-export', [DataExportController::class, 'index'])->name('data-export.index');
            Route::post('data-export', [DataExportController::class, 'download'])->middleware('throttle:3,60')->name('data-export.download');
        });

        // Supporting documents: the controller checks the record kind's permissions.
        Route::post('{subjects}/{id}/attachments', [AttachmentController::class, 'store'])
            ->whereIn('subjects', array_keys(Attachments::SUBJECTS))->whereUuid('id')->name('attachments.store');
        Route::get('attachments/{attachment}', [AttachmentController::class, 'download'])->whereUuid('attachment')->name('attachments.download');

        // Chart of accounts and each account's ledger.
        Route::middleware('can:finance.accounts.view')->group(function () {
            Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
            Route::get('accounts/{account}', [AccountController::class, 'show'])->whereUuid('account')->name('accounts.show');
        });
        Route::middleware('can:finance.accounts.manage')->group(function () {
            Route::post('accounts', [AccountController::class, 'store'])->name('accounts.store');
            Route::put('accounts/{account}', [AccountController::class, 'update'])->whereUuid('account')->name('accounts.update');
        });

        // Dimensions: cost centres, projects, and the optional activities, funds, grants.
        Route::middleware('can:finance.accounts.view')->group(function () {
            Route::get('dimensions', [DimensionController::class, 'index'])->name('dimensions.index');
        });
        Route::middleware('can:finance.accounts.manage')->group(function () {
            Route::post('dimensions', [DimensionController::class, 'store'])->name('dimensions.store');
            Route::put('dimensions/{value}', [DimensionController::class, 'update'])->whereUuid('value')->name('dimensions.update');
            Route::put('dimensions-settings', [DimensionController::class, 'settings'])->name('dimensions.settings');
        });

        // Journals.
        Route::middleware('can:finance.journals.view')->group(function () {
            Route::get('journals', [JournalController::class, 'index'])->name('journals.index');
            Route::get('journals/{journal}', [JournalController::class, 'show'])->whereUuid('journal')->name('journals.show');
        });
        // Whoever may only prepare has the journal held: JournalController::store.
        Route::middleware(RequireAnyPermission::class.':finance.journals.prepare,finance.journals.post')->group(function () {
            Route::get('journals/create', [JournalController::class, 'create'])->name('journals.create');
            Route::post('journals', [JournalController::class, 'store'])->name('journals.store');
        });
        Route::middleware('can:finance.journals.reverse')->group(function () {
            Route::post('journals/{journal}/reverse', [JournalController::class, 'reverse'])->whereUuid('journal')->name('journals.reverse');
        });

        // Journal approvals (maker-checker): drafts wait for a second person.
        Route::middleware('can:finance.journals.view')->group(function () {
            Route::get('journal-approvals', [JournalApprovalController::class, 'index'])->name('journal-approvals.index');
        });
        Route::middleware(RequireAnyPermission::class.':finance.journals.prepare,finance.journals.post')->group(function () {
            Route::post('journal-approvals/{draft}/withdraw', [JournalApprovalController::class, 'withdraw'])->whereUuid('draft')->name('journal-approvals.withdraw');
        });
        // Approvers, and members approving in an approver's place (App\Finance\Delegations):
        // the controller checks which.
        Route::middleware(RequireAnyPermission::class.':'.JournalApprovals::PERMISSION.',finance.journals.view')->group(function () {
            Route::post('journal-approvals/{draft}/approve', [JournalApprovalController::class, 'approve'])->whereUuid('draft')->name('journal-approvals.approve');
        });
        Route::middleware('can:'.JournalApprovals::PERMISSION)->group(function () {
            Route::post('journal-approvals/{draft}/return', [JournalApprovalController::class, 'returnForCorrection'])->whereUuid('draft')->name('journal-approvals.return');
            Route::post('journal-approvals/{draft}/reject', [JournalApprovalController::class, 'reject'])->whereUuid('draft')->name('journal-approvals.reject');
        });
        // Which of the two: App\Finance\JournalApprovals, by what the journal does.
        Route::middleware(RequireAnyPermission::class.':'.JournalApprovals::PERMISSION.',finance.payments.approve')->group(function () {
            Route::post('recurring-journals/{recurringJournal}/approve', [RecurringJournalController::class, 'approve'])->whereUuid('recurringJournal')->name('recurring-journals.approve');
        });

        // The approval rules: approvals.view reads them (auditors among its
        // holders); only approvals.configure changes them, not the approvers.
        Route::middleware(RequireAnyPermission::class.':finance.approvals.view,finance.approvals.configure')->group(function () {
            Route::get('approval-rules', ApprovalRulesController::class)->name('approval-rules.index');
        });
        Route::middleware('can:finance.approvals.configure')->group(function () {
            Route::put('journal-approvals/settings', [JournalApprovalController::class, 'settings'])->name('journal-approvals.settings');
            Route::put('payment-requests/settings', [PaymentRequestController::class, 'settings'])->name('payment-requests.settings');
            Route::put('budgets/control', [BudgetController::class, 'control'])->name('budgets.control');
            Route::put('budgets/approval', [BudgetController::class, 'approval'])->name('budgets.approval');
            Route::put('reconciliation/adjustment-approval', [BankStatementController::class, 'adjustmentApproval'])->name('reconciliation.adjustment-approval');
            Route::put('approval-rules/segregation', [ApprovalRulesController::class, 'segregation'])->name('approval-rules.segregation');
            Route::put('petty-cash/settings', [PettyCashController::class, 'limit'])->name('petty-cash.settings');
            Route::put('approval-rules/levels/{subject}', [ApprovalRulesController::class, 'levels'])->whereIn('subject', ApprovalLevels::SUBJECTS)->name('approval-rules.levels');
        });

        // Payment requests: prepare, review, approve, disburse. Each step is
        // checked again in App\Finance\PaymentRequests. Apart from products'
        // events and opening balances, this is how money leaves a bank.
        Route::middleware(RequireAnyPermission::class.':finance.payments.view,finance.payments.prepare')->group(function () {
            Route::get('payment-requests', [PaymentRequestController::class, 'index'])->name('payment-requests.index');
        });
        Route::middleware('can:finance.payments.prepare')->group(function () {
            Route::get('payment-requests/create', [PaymentRequestController::class, 'create'])->name('payment-requests.create');
            Route::post('payment-requests', [PaymentRequestController::class, 'store'])->name('payment-requests.store');
        });
        // Only the preparer withdraws (PaymentRequests::withdraw), whichever
        // way their request was raised: the form, a held journal, reversal or tax settlement.
        Route::middleware(RequireAnyPermission::class.':'.PaymentRequests::RAISED_BY)->group(function () {
            Route::post('payment-requests/{paymentRequest}/withdraw', [PaymentRequestController::class, 'withdraw'])->whereUuid('paymentRequest')->name('payment-requests.withdraw');
        });
        // Scheduled payment runs (App\Finance\PaymentRuns).
        Route::middleware(RequireAnyPermission::class.':finance.payments.view,finance.payments.prepare')->group(function () {
            Route::get('payment-runs', [PaymentRunController::class, 'index'])->name('payment-runs.index');
        });
        Route::middleware('can:finance.payments.prepare')->group(function () {
            Route::post('payment-runs', [PaymentRunController::class, 'store'])->name('payment-runs.store');
            Route::post('payment-runs/{run}/raise', [PaymentRunController::class, 'raise'])->whereUuid('run')->name('payment-runs.raise');
            Route::post('payment-runs/{run}/cancel', [PaymentRunController::class, 'cancel'])->whereUuid('run')->name('payment-runs.cancel');
        });
        Route::middleware('can:finance.payments.review')->group(function () {
            Route::post('payment-requests/{paymentRequest}/review', [PaymentRequestController::class, 'review'])->whereUuid('paymentRequest')->name('payment-requests.review');
        });
        // Approvers, and members approving in an approver's place (App\Finance\Delegations):
        // the controller checks which.
        Route::middleware(RequireAnyPermission::class.':finance.payments.approve,finance.payments.view')->group(function () {
            Route::post('payment-requests/{paymentRequest}/approve', [PaymentRequestController::class, 'approve'])->whereUuid('paymentRequest')->name('payment-requests.approve');
        });
        Route::middleware(RequireAnyPermission::class.':finance.payments.review,finance.payments.approve,finance.payments.view')->group(function () {
            Route::post('payment-requests/{paymentRequest}/reject', [PaymentRequestController::class, 'reject'])->whereUuid('paymentRequest')->name('payment-requests.reject');
            Route::post('payment-requests/{paymentRequest}/return', [PaymentRequestController::class, 'returnForCorrection'])->whereUuid('paymentRequest')->name('payment-requests.return');
        });
        // Delegations::create checks the delegator holds the approval being handed over.
        Route::middleware(RequireAnyPermission::class.':finance.payments.approve,'.JournalApprovals::PERMISSION.','.BillApprovals::PERMISSION)->group(function () {
            Route::post('delegations', [DelegationController::class, 'store'])->name('delegations.store');
        });
        Route::middleware(RequireAnyPermission::class.':finance.payments.approve,'.JournalApprovals::PERMISSION.','.BillApprovals::PERMISSION.',finance.approvals.configure')->group(function () {
            Route::post('delegations/{delegation}/revoke', [DelegationController::class, 'revoke'])->whereUuid('delegation')->name('delegations.revoke');
        });
        Route::middleware('can:finance.payments.disburse')->group(function () {
            Route::post('payment-requests/{paymentRequest}/disburse', [PaymentRequestController::class, 'disburse'])->whereUuid('paymentRequest')->name('payment-requests.disburse');
        });

        // Spending Projects hands to Finance: taken in as a payment request
        // (then reviewed, approved and disbursed above), or refused.
        Route::middleware(RequireAnyPermission::class.':finance.payments.view,finance.payments.prepare')->group(function () {
            Route::get('project-requests', [ProjectSpendingController::class, 'index'])->name('project-requests.index');
        });
        Route::middleware('can:finance.payments.prepare')->group(function () {
            Route::post('project-requests/{projectRequest}/prepare', [ProjectSpendingController::class, 'prepare'])->whereUuid('projectRequest')->name('project-requests.prepare');
        });
        Route::middleware(RequireAnyPermission::class.':finance.payments.review,finance.payments.approve')->group(function () {
            Route::post('project-requests/{projectRequest}/refuse', [ProjectSpendingController::class, 'refuse'])->whereUuid('projectRequest')->name('project-requests.refuse');
        });

        // Recurring journals: posted on a schedule (finance:recurring), or now.
        Route::middleware('can:finance.journals.view')->group(function () {
            Route::get('recurring-journals', [RecurringJournalController::class, 'index'])->name('recurring-journals.index');
        });
        Route::middleware('can:finance.journals.post')->group(function () {
            Route::get('recurring-journals/create', [RecurringJournalController::class, 'create'])->name('recurring-journals.create');
            Route::post('recurring-journals', [RecurringJournalController::class, 'store'])->name('recurring-journals.store');
            Route::get('recurring-journals/{recurringJournal}/edit', [RecurringJournalController::class, 'edit'])->whereUuid('recurringJournal')->name('recurring-journals.edit');
            Route::put('recurring-journals/{recurringJournal}', [RecurringJournalController::class, 'update'])->whereUuid('recurringJournal')->name('recurring-journals.update');
            Route::post('recurring-journals/{recurringJournal}/toggle', [RecurringJournalController::class, 'toggle'])->whereUuid('recurringJournal')->name('recurring-journals.toggle');
            Route::post('recurring-journals/{recurringJournal}/run', [RecurringJournalController::class, 'run'])->whereUuid('recurringJournal')->name('recurring-journals.run');
            Route::delete('recurring-journals/{recurringJournal}', [RecurringJournalController::class, 'destroy'])->whereUuid('recurringJournal')->name('recurring-journals.destroy');
        });

        // Financial years, month locks, year-end close and opening balances.
        Route::middleware('can:finance.journals.view')->group(function () {
            Route::get('periods', [PeriodController::class, 'index'])->name('periods.index');
        });
        Route::middleware('can:finance.periods.manage')->group(function () {
            Route::post('reports/notes', [StatementNoteController::class, 'store'])->name('notes.store');
            Route::put('reports/notes/{note}', [StatementNoteController::class, 'update'])->whereUuid('note')->name('notes.update');
            Route::delete('reports/notes/{note}', [StatementNoteController::class, 'destroy'])->whereUuid('note')->name('notes.destroy');
            Route::post('periods/years', [PeriodController::class, 'storeYear'])->name('periods.years.store');
            Route::post('periods/{period}/lock', [PeriodController::class, 'lock'])->whereUuid('period')->name('periods.lock');
            Route::post('periods/{period}/unlock', [PeriodController::class, 'unlock'])->whereUuid('period')->name('periods.unlock');
            Route::post('periods/years/{year}/close', [PeriodController::class, 'close'])->whereUuid('year')->name('periods.years.close');
            Route::post('periods/years/{year}/reopen', [PeriodController::class, 'reopen'])->whereUuid('year')->name('periods.years.reopen');
            Route::get('opening-balances', [OpeningBalanceController::class, 'edit'])->name('opening-balances.edit');
            Route::put('opening-balances', [OpeningBalanceController::class, 'update'])->name('opening-balances.update');
        });

        // Payables.
        Route::middleware('can:finance.payables.view')->group(function () {
            Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
            Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->whereUuid('supplier')->name('suppliers.show');
            Route::get('bills', [BillController::class, 'index'])->name('bills.index');
            Route::get('bills/{bill}', [BillController::class, 'show'])->whereUuid('bill')->name('bills.show');
            Route::get('supplier-payments', [SupplierPaymentController::class, 'index'])->name('supplier-payments.index');
            Route::get('suppliers/{supplier}/statement', [SupplierController::class, 'statement'])->whereUuid('supplier')->name('suppliers.statement');
            Route::get('purchase-orders', [PurchaseOrderController::class, 'index'])->name('purchase-orders.index');
            Route::get('purchase-orders/raised', [RaisedOrderController::class, 'index'])->name('purchase-orders.raised');
            Route::get('purchase-orders/raised/{order}/print', [RaisedOrderController::class, 'print'])->whereUuid('order')->name('purchase-orders.print');
        });
        // Orders raised in Finance (App\Finance\PurchaseOrders): one person prepares, another approves.
        Route::middleware('can:finance.purchase_orders.manage')->group(function () {
            Route::post('purchase-orders/raised', [RaisedOrderController::class, 'store'])->name('purchase-orders.store');
            Route::post('purchase-orders/raised/{order}/cancel', [RaisedOrderController::class, 'cancel'])->whereUuid('order')->name('purchase-orders.cancel');
            Route::post('purchase-orders/raised/{order}/receive', [RaisedOrderController::class, 'receive'])->whereUuid('order')->name('purchase-orders.receive');
            Route::post('purchase-orders/raised/{order}/match', [RaisedOrderController::class, 'match'])->whereUuid('order')->name('purchase-orders.match');
        });
        Route::post('purchase-orders/raised/{order}/approve', [RaisedOrderController::class, 'approve'])->middleware('can:finance.purchase_orders.approve')->whereUuid('order')->name('purchase-orders.approve');
        Route::middleware('can:finance.bills.manage')->group(function () {
            // Debit notes and amounts on account set against bills (App\Finance\SupplierAccounts).
            Route::post('suppliers/{supplier}/debit-notes', [SupplierController::class, 'debitNote'])->whereUuid('supplier')->name('suppliers.debit-notes.store');
            Route::post('supplier-credits/{credit}/apply', [SupplierController::class, 'applyCredit'])->whereUuid('credit')->name('supplier-credits.apply');
            Route::post('supplier-payments/{payment}/apply', [SupplierController::class, 'applyPayment'])->whereUuid('payment')->name('supplier-payments.apply');
            Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
            Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->whereUuid('supplier')->name('suppliers.update');
            Route::get('bills/create', [BillController::class, 'create'])->name('bills.create');
            Route::post('bills', [BillController::class, 'store'])->name('bills.store');
            Route::post('bill-approvals/{draft}/withdraw', [BillApprovalController::class, 'withdraw'])->whereUuid('draft')->name('bill-approvals.withdraw');
        });
        // Bill approval (App\Finance\BillApprovals): bills waiting outside the books.
        Route::middleware(RequireAnyPermission::class.':finance.payables.view,'.BillApprovals::PERMISSION)->group(function () {
            Route::get('bill-approvals', [BillApprovalController::class, 'index'])->name('bill-approvals.index');
        });
        // Approvers, and members approving in an approver's place (Delegations): the controller checks which.
        Route::middleware(RequireAnyPermission::class.':finance.payables.view,'.BillApprovals::PERMISSION)->group(function () {
            Route::post('bill-approvals/{draft}/approve', [BillApprovalController::class, 'approve'])->whereUuid('draft')->name('bill-approvals.approve');
        });
        Route::middleware('can:'.BillApprovals::PERMISSION)->group(function () {
            Route::post('bill-approvals/{draft}/return', [BillApprovalController::class, 'returnForCorrection'])->whereUuid('draft')->name('bill-approvals.return');
            Route::post('bill-approvals/{draft}/reject', [BillApprovalController::class, 'reject'])->whereUuid('draft')->name('bill-approvals.reject');
        });
        Route::middleware('can:finance.approvals.configure')->group(function () {
            Route::put('bill-approvals/settings', [BillApprovalController::class, 'settings'])->name('bill-approvals.settings');
        });

        // Receivables.
        Route::middleware('can:finance.receivables.view')->group(function () {
            Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
            Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->whereUuid('invoice')->name('invoices.show');
            Route::get('customer-payments', [CustomerPaymentController::class, 'index'])->name('customer-payments.index');
            Route::get('customer-statement', [InvoiceController::class, 'statement'])->name('customer-statement');
        });
        Route::middleware('can:finance.receivables.manage')->group(function () {
            Route::get('invoices/create', [InvoiceController::class, 'create'])->name('invoices.create');
            Route::post('invoices', [InvoiceController::class, 'store'])->name('invoices.store');
            Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void'])->whereUuid('invoice')->name('invoices.void');
        });
        Route::middleware(RequireAnyPermission::class.':finance.receivables.manage,finance.receipts.record')->group(function () {
            Route::post('invoices/{invoice}/payments', [CustomerPaymentController::class, 'store'])->whereUuid('invoice')->name('customer-payments.store');
        });

        // Banks and cash.
        Route::middleware('can:finance.banking.view')->group(function () {
            Route::get('banking', [BankingController::class, 'index'])->name('banking.index');
        });
        // Staff advances (App\Finance\Advances): paid out as payment requests;
        // accounted for or written off, then approved by someone else.
        Route::middleware(RequireAnyPermission::class.':finance.payments.view,finance.payments.prepare')->group(function () {
            Route::get('advances', [AdvanceController::class, 'index'])->name('advances.index');
            Route::get('advances/{advance}', [AdvanceController::class, 'show'])->whereUuid('advance')->name('advances.show');
        });
        Route::middleware('can:finance.payments.prepare')->group(function () {
            Route::post('staff-members', [AdvanceController::class, 'storeStaff'])->name('staff-members.store');
            Route::put('staff-members/{staff}', [AdvanceController::class, 'updateStaff'])->whereUuid('staff')->name('staff-members.update');
            Route::post('advances/{advance}/settlements', [AdvanceController::class, 'account'])->whereUuid('advance')->name('advances.settlements.store');
            Route::post('advances/{advance}/write-off', [AdvanceController::class, 'writeOff'])->whereUuid('advance')->name('advances.write-off');
        });
        Route::middleware('can:finance.payments.approve')->group(function () {
            Route::post('advance-settlements/{settlement}/approve', [AdvanceController::class, 'approve'])->whereUuid('settlement')->name('advance-settlements.approve');
            Route::post('advance-settlements/{settlement}/reject', [AdvanceController::class, 'reject'])->whereUuid('settlement')->name('advance-settlements.reject');
        });
        // Money out and transfers: payment requests, above.
        Route::middleware('can:finance.receipts.record')->group(function () {
            Route::post('banking/money-in', [BankingController::class, 'moneyIn'])->name('banking.money-in');
        });

        // Petty cash funds (App\Finance\PettyCash checks who may act on which
        // fund: only its custodian pays from it, nobody else's checks or counts
        // are theirs, and so on).
        Route::middleware('can:finance.banking.view')->group(function () {
            Route::get('petty-cash', [PettyCashController::class, 'index'])->name('petty-cash.index');
            Route::get('petty-cash/{fund}', [PettyCashController::class, 'show'])->whereUuid('fund')->name('petty-cash.show');
            Route::get('petty-cash/{fund}/vouchers/{voucher}/receipt', [PettyCashController::class, 'receipt'])->whereUuid(['fund', 'voucher'])->scopeBindings()->name('petty-cash.receipt');
        });
        Route::middleware('can:finance.pettycash.manage')->group(function () {
            Route::post('petty-cash', [PettyCashController::class, 'store'])->name('petty-cash.store');
            Route::put('petty-cash/{fund}', [PettyCashController::class, 'update'])->whereUuid('fund')->name('petty-cash.update');
            Route::put('petty-cash/{fund}/custodian', [PettyCashController::class, 'custodian'])->whereUuid('fund')->name('petty-cash.custodian');
            Route::post('petty-cash/{fund}/close', [PettyCashController::class, 'close'])->whereUuid('fund')->name('petty-cash.close');
        });
        Route::middleware('can:finance.pettycash.record')->group(function () {
            Route::post('petty-cash/{fund}/vouchers', [PettyCashController::class, 'pay'])->whereUuid('fund')->name('petty-cash.vouchers.store');
        });
        Route::middleware(RequireAnyPermission::class.':finance.pettycash.record,finance.pettycash.manage')->group(function () {
            Route::post('petty-cash/{fund}/replenish', [PettyCashController::class, 'replenish'])->whereUuid('fund')->name('petty-cash.replenish');
        });
        Route::middleware('can:finance.payments.review')->group(function () {
            Route::post('petty-cash/{fund}/vouchers/{voucher}/verify', [PettyCashController::class, 'verify'])->whereUuid(['fund', 'voucher'])->scopeBindings()->name('petty-cash.vouchers.verify');
            Route::post('petty-cash/{fund}/vouchers/{voucher}/reject', [PettyCashController::class, 'reject'])->whereUuid(['fund', 'voucher'])->scopeBindings()->name('petty-cash.vouchers.reject');
        });
        Route::middleware('can:finance.banking.reconcile')->group(function () {
            Route::post('petty-cash/{fund}/counts', [PettyCashController::class, 'count'])->whereUuid('fund')->name('petty-cash.counts.store');
        });

        // Proposed bank adjustments: posted or rejected by a journal approver, not their proposer.
        Route::middleware('can:'.Reconciliation::APPROVE_PERMISSION)->group(function () {
            Route::post('reconciliation/lines/{line}/approve', [BankStatementController::class, 'approveAdjustment'])->whereUuid('line')->name('reconciliation.lines.approve');
            Route::post('reconciliation/lines/{line}/reject', [BankStatementController::class, 'rejectAdjustment'])->whereUuid('line')->name('reconciliation.lines.reject');
        });

        // Bank statements and reconciliation.
        Route::middleware('can:finance.banking.view')->group(function () {
            Route::get('reconciliation', [BankStatementController::class, 'index'])->name('reconciliation.index');
            Route::get('reconciliation/{statement}', [BankStatementController::class, 'show'])->whereUuid('statement')->name('reconciliation.show');
            Route::get('bank-rules', [BankRuleController::class, 'index'])->name('bank-rules.index');
        });
        Route::middleware('can:finance.banking.reconcile')->group(function () {
            Route::post('reconciliation', [BankStatementController::class, 'store'])->name('reconciliation.store');
            Route::delete('reconciliation/{statement}', [BankStatementController::class, 'destroy'])->whereUuid('statement')->name('reconciliation.destroy');
            Route::post('reconciliation/{statement}/auto', [BankStatementController::class, 'auto'])->whereUuid('statement')->name('reconciliation.auto');
            Route::post('reconciliation/{statement}/reconcile', [BankStatementController::class, 'reconcile'])->whereUuid('statement')->name('reconciliation.reconcile');
            Route::post('reconciliation/{statement}/undo', [BankStatementController::class, 'undo'])->whereUuid('statement')->name('reconciliation.undo');
            Route::post('reconciliation/lines/{line}/match', [BankStatementController::class, 'match'])->whereUuid('line')->name('reconciliation.lines.match');
            Route::post('reconciliation/lines/{line}/unmatch', [BankStatementController::class, 'unmatch'])->whereUuid('line')->name('reconciliation.lines.unmatch');
            Route::post('reconciliation/lines/{line}/enter', [BankStatementController::class, 'enter'])->whereUuid('line')->name('reconciliation.lines.enter');
            Route::post('reconciliation/sheet', [BankStatementController::class, 'sheet'])->name('reconciliation.sheet');
            Route::post('reconciliation/{statement}/group', [BankStatementController::class, 'group'])->whereUuid('statement')->name('reconciliation.group');
            Route::post('bank-rules', [BankRuleController::class, 'store'])->name('bank-rules.store');
            Route::delete('bank-rules/{rule}', [BankRuleController::class, 'destroy'])->whereUuid('rule')->name('bank-rules.destroy');
        });

        // Tax codes and returns.
        Route::middleware('can:finance.reports.view')->group(function () {
            Route::get('tax-codes', [TaxCodeController::class, 'index'])->name('tax-codes.index');
            Route::get('withholding', [WithholdingController::class, 'index'])->name('withholding.index');
            Route::get('tax-returns', [TaxReturnController::class, 'index'])->name('tax-returns.index');
            Route::get('tax-returns/{return}', [TaxReturnController::class, 'show'])->whereUuid('return')->name('tax-returns.show');
        });
        Route::middleware('can:finance.tax.manage')->group(function () {
            Route::post('withholding', [WithholdingController::class, 'store'])->name('withholding.store');
            Route::put('withholding/{rate}', [WithholdingController::class, 'update'])->whereUuid('rate')->name('withholding.update');
            Route::post('tax-codes', [TaxCodeController::class, 'store'])->name('tax-codes.store');
            Route::put('tax-codes/{code}', [TaxCodeController::class, 'update'])->whereUuid('code')->name('tax-codes.update');
            Route::post('tax-returns', [TaxReturnController::class, 'store'])->name('tax-returns.store');
            Route::post('tax-returns/{return}/settle', [TaxReturnController::class, 'settle'])->whereUuid('return')->name('tax-returns.settle');
            Route::delete('tax-returns/{return}', [TaxReturnController::class, 'destroy'])->whereUuid('return')->name('tax-returns.destroy');
        });

        // Donors and grants.
        Route::middleware('can:finance.reports.view')->group(function () {
            Route::get('grants', [GrantController::class, 'index'])->name('grants.index');
            Route::get('grants/{grant}', [GrantController::class, 'show'])->whereUuid('grant')->name('grants.show');
            Route::get('grants/{grant}/report', [GrantController::class, 'report'])->whereUuid('grant')->name('grants.report');
            Route::get('grants/funds', [GrantController::class, 'funds'])->name('grants.funds');
            Route::get('grants/{grant}/layouts', [DonorLayoutController::class, 'index'])->whereUuid('grant')->name('grants.layouts.index');
            Route::get('grant-layouts/{layout}', [DonorLayoutController::class, 'show'])->whereUuid('layout')->name('grants.layouts.show');
        });
        Route::middleware('can:'.Grants::PERMISSION)->group(function () {
            Route::post('donors', [GrantController::class, 'storeDonor'])->name('donors.store');
            Route::post('grants', [GrantController::class, 'store'])->name('grants.store');
            Route::post('grants/{grant}/layouts', [DonorLayoutController::class, 'storeTemplate'])->whereUuid('grant')->name('grants.layouts.store');
            Route::put('grant-layouts/{layout}', [DonorLayoutController::class, 'update'])->whereUuid('layout')->name('grants.layouts.update');
            Route::post('grants/{grant}/eligibility-rules', [GrantEligibilityController::class, 'store'])->whereUuid('grant')->name('grants.eligibility.store');
            Route::put('grants/{grant}/eligibility-blocking', [GrantEligibilityController::class, 'blocking'])->whereUuid('grant')->name('grants.eligibility.blocking');
            Route::delete('grant-eligibility-rules/{rule}', [GrantEligibilityController::class, 'destroy'])->whereUuid('rule')->name('grants.eligibility.destroy');
            Route::delete('grant-layouts/{layout}', [DonorLayoutController::class, 'destroy'])->whereUuid('layout')->name('grants.layouts.destroy');
            Route::post('grants/recognise', [GrantController::class, 'recognise'])->name('grants.recognise');
            Route::post('grants/{grant}/receipts', [GrantController::class, 'receive'])->whereUuid('grant')->name('grants.receive');
            Route::post('grants/{grant}/refunds', [GrantController::class, 'refund'])->whereUuid('grant')->name('grants.refund');
            Route::put('grants/{grant}/schedule', [GrantController::class, 'schedule'])->whereUuid('grant')->name('grants.schedule');
            Route::post('grants/{grant}/close', [GrantController::class, 'close'])->whereUuid('grant')->name('grants.close');
        });

        // Budgets.
        Route::middleware(RequireAnyPermission::class.':finance.reports.view,'.BudgetApprovals::PERMISSION)->group(function () {
            Route::get('budgets', [BudgetController::class, 'index'])->name('budgets.index');
            Route::get('budgets/{budget}', [BudgetController::class, 'show'])->whereUuid('budget')->name('budgets.show');
        });
        Route::middleware('can:finance.reports.view')->group(function () {
            Route::get('reports/budget-vs-actual', [BudgetController::class, 'report'])->name('reports.budget-vs-actual');
        });
        Route::middleware('can:finance.budgets.manage')->group(function () {
            Route::get('budget-templates', [BudgetTemplateController::class, 'index'])->name('budget-templates.index');
            Route::post('budget-templates', [BudgetTemplateController::class, 'store'])->name('budget-templates.store');
            Route::post('budget-templates/{template}/version', [BudgetTemplateController::class, 'version'])->whereUuid('template')->name('budget-templates.version');
            Route::post('budget-templates/{template}/apply', [BudgetTemplateController::class, 'apply'])->whereUuid('template')->name('budget-templates.apply');
            Route::post('budgets', [BudgetController::class, 'store'])->name('budgets.store');
            Route::put('budgets/{budget}', [BudgetController::class, 'update'])->whereUuid('budget')->name('budgets.update');
            Route::delete('budgets/{budget}', [BudgetController::class, 'destroy'])->whereUuid('budget')->name('budgets.destroy');
            Route::post('budgets/{budget}/submit', [BudgetController::class, 'submit'])->whereUuid('budget')->name('budgets.submit');
            Route::post('budgets/{budget}/revise', [BudgetController::class, 'revise'])->whereUuid('budget')->name('budgets.revise');
            Route::post('budgets/{budget}/revision', [BudgetController::class, 'revision'])->whereUuid('budget')->name('budgets.revision');
            Route::post('budgets/{budget}/forecast', [BudgetController::class, 'forecast'])->whereUuid('budget')->name('budgets.forecast');
            Route::post('budgets/{budget}/transfers', [BudgetController::class, 'transfer'])->whereUuid('budget')->name('budgets.transfer');
        });
        Route::middleware('can:'.BudgetApprovals::PERMISSION)->group(function () {
            Route::post('budgets/{budget}/approve', [BudgetController::class, 'approve'])->whereUuid('budget')->name('budgets.approve');
            Route::post('budgets/{budget}/return', [BudgetController::class, 'returnToDraft'])->whereUuid('budget')->name('budgets.return');
            Route::post('budget-transfers/{transfer}/approve', [BudgetController::class, 'approveTransfer'])->whereUuid('transfer')->name('budget-transfers.approve');
            Route::post('budget-transfers/{transfer}/reject', [BudgetController::class, 'rejectTransfer'])->whereUuid('transfer')->name('budget-transfers.reject');
        });

        // Fixed assets: categories, the register and depreciation (plan feature).
        Route::middleware([RequireFeature::class.':'.FixedAssets::FEATURE, 'can:finance.accounts.view'])->group(function () {
            Route::get('fixed-assets', [FixedAssetController::class, 'index'])->name('fixed-assets.index');
            Route::get('fixed-assets/follow-up', [FixedAssetController::class, 'followUp'])->name('fixed-assets.follow-up');
            Route::get('fixed-assets/{asset}', [FixedAssetController::class, 'show'])->whereUuid('asset')->name('fixed-assets.show');
            Route::get('asset-categories', [AssetCategoryController::class, 'index'])->name('asset-categories.index');
            Route::get('depreciation', [DepreciationController::class, 'index'])->name('depreciation.index');
        });
        Route::middleware([RequireFeature::class.':'.FixedAssets::FEATURE, 'can:finance.assets.manage'])->group(function () {
            Route::post('fixed-assets', [FixedAssetController::class, 'store'])->name('fixed-assets.store');
            Route::post('fixed-assets/{asset}/dispose', [FixedAssetController::class, 'dispose'])->whereUuid('asset')->name('fixed-assets.dispose');
            Route::post('fixed-assets/{asset}/revalue', [FixedAssetController::class, 'revalue'])->whereUuid('asset')->name('fixed-assets.revalue');
            Route::post('fixed-assets/{asset}/transfer', [FixedAssetController::class, 'transfer'])->whereUuid('asset')->name('fixed-assets.transfer');
            Route::post('fixed-assets/{asset}/log', [FixedAssetController::class, 'log'])->whereUuid('asset')->name('fixed-assets.log');
            Route::post('asset-categories', [AssetCategoryController::class, 'store'])->name('asset-categories.store');
            Route::put('asset-categories/{category}', [AssetCategoryController::class, 'update'])->whereUuid('category')->name('asset-categories.update');
            Route::post('depreciation', [DepreciationController::class, 'store'])->name('depreciation.store');
            Route::delete('depreciation/{run}', [DepreciationController::class, 'destroy'])->whereUuid('run')->name('depreciation.destroy');
        });

        // Other currencies: exchange rates and revaluation (plan feature).
        Route::middleware([RequireFeature::class.':'.Currencies::FEATURE, 'can:finance.reports.view'])->group(function () {
            Route::get('currencies', [CurrencyController::class, 'index'])->name('currencies.index');
            Route::get('reports/exchange', [CurrencyController::class, 'report'])->name('reports.exchange');
        });
        Route::middleware([RequireFeature::class.':'.Currencies::FEATURE, 'can:finance.currencies.manage'])->group(function () {
            Route::post('currencies/rates', [CurrencyController::class, 'storeRate'])->name('currencies.rates.store');
            Route::delete('currencies/rates/{rate}', [CurrencyController::class, 'destroyRate'])->whereUuid('rate')->name('currencies.rates.destroy');
            Route::post('currencies/revaluations', [CurrencyController::class, 'revalue'])->name('currencies.revalue');
        });

        // Statements.
        Route::middleware('can:finance.reports.view')->group(function () {
            Route::get('reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
            Route::get('reports/profit-and-loss', [ReportController::class, 'profitAndLoss'])->name('reports.profit-and-loss');
            Route::get('reports/profit-and-loss-by-dimension', [ReportController::class, 'profitAndLossByDimension'])->name('reports.profit-and-loss-by-dimension');
            Route::get('documents', [DocumentRegisterController::class, 'index'])->name('documents.index');
            Route::get('reports/direct-indirect', [ReportController::class, 'directIndirect'])->name('reports.direct-indirect');
            Route::get('reports/notes', [StatementNoteController::class, 'index'])->name('reports.notes');
            Route::get('reports/balance-sheet', [ReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
            Route::get('reports/schedules', [ReportController::class, 'schedules'])->name('reports.schedules');
            Route::get('reports/changes-in-equity', [ReportController::class, 'changesInEquity'])->name('reports.changes-in-equity');
            Route::get('reports/cash-forecast', [ReportController::class, 'cashForecast'])->name('reports.cash-forecast');
            Route::get('reports/cash-flow', [ReportController::class, 'cashFlow'])->name('reports.cash-flow');
            Route::get('reports/ratios', [ReportController::class, 'ratios'])->name('reports.ratios');
            Route::get('reports/cashbook', [ReportController::class, 'cashbook'])->name('reports.cashbook');
            Route::get('reports/general-ledger', [ReportController::class, 'generalLedger'])->name('reports.general-ledger');
            Route::get('reports/aged-receivables', [ReportController::class, 'agedReceivables'])->name('reports.aged-receivables');
            Route::get('reports/aged-payables', [ReportController::class, 'agedPayables'])->name('reports.aged-payables');
        });

    });
