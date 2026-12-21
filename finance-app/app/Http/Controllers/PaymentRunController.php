<?php

namespace App\Http\Controllers;

use App\Finance\Currencies;
use App\Finance\PaymentRuns;
use App\Models\Account;
use App\Models\PaymentRun;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Scheduled payment runs (RFQ 5.5.10): see them, schedule one, cancel it or raise it now.
 * The requests a run raises are handled on Payment requests.
 */
class PaymentRunController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->user($request);

        return Inertia::render('payment-runs/index', [
            'runs' => PaymentRun::query()->with(['account', 'creator'])->orderByDesc('run_on')->orderByDesc('number')->limit(100)->get()->map(fn (PaymentRun $run) => [
                'id' => $run->id,
                'number' => $run->number,
                'name' => $run->name,
                'runOn' => $run->run_on->toDateString(),
                'dueBy' => $run->due_by->toDateString(),
                'account' => $run->account->label(),
                'status' => $run->status,
                'createdBy' => $run->creator->name,
                'raisedAt' => $run->raised_at?->toIso8601String(),
                'result' => $run->result,
                'canCancel' => $run->status === PaymentRun::SCHEDULED && ($run->created_by === $user->id || $user->can('finance.approvals.configure')),
            ]),
            'banks' => Account::query()->banks()->where('active', true)
                ->when(! Currencies::enabled(), fn ($query) => $query->whereNull('currency'))
                ->orderBy('code')->get()->map(fn (Account $account) => ['id' => $account->id, 'label' => $account->label()]),
            'canSchedule' => $user->can('finance.payments.prepare'),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function store(Request $request, PaymentRuns $runs): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'run_on' => ['required', 'date_format:Y-m-d'],
            'due_by' => ['required', 'date_format:Y-m-d'],
            'account_id' => ['required', 'uuid', $this->openAccount(bank: true)],
        ]);
        $run = $runs->schedule($data['name'], CarbonImmutable::parse($data['run_on']), CarbonImmutable::parse($data['due_by']), Account::query()->findOrFail($data['account_id']), $this->user($request));

        return back()->with('success', "{$run->number} scheduled for {$run->run_on->toDateString()}.");
    }

    public function raise(Request $request, PaymentRun $run, PaymentRuns $runs): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($run->created_by === $user->id || $user->can('finance.approvals.configure'), 403);
        $raised = $runs->raise($run, $user);
        $count = count($raised->result['requests'] ?? []);

        return back()->with('success', "{$raised->number} raised {$count} payment request".($count === 1 ? '' : 's').'.');
    }

    public function cancel(Request $request, PaymentRun $run, PaymentRuns $runs): RedirectResponse
    {
        $runs->cancel($run, $this->user($request));

        return back()->with('success', "{$run->number} cancelled.");
    }
}
