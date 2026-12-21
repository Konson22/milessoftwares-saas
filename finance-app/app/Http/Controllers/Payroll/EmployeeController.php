<?php

namespace App\Http\Controllers\Payroll;

use App\Finance\Payroll\Allocations;
use App\Finance\Payroll\AuditTrail;
use App\Finance\Payroll\Staff;
use App\Finance\Payroll\StaffScope;
use App\Finance\Payroll\Structure;
use App\Http\Controllers\Controller;
use App\Models\DimensionValue;
use App\Models\Employee;
use App\Models\EmployeeComponent;
use App\Models\EmployeePay;
use App\Models\PayComponent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * People on the payroll. Someone HR (or a product) keeps in step shows
 * where they come from; their work details are changed there.
 */
class EmployeeController extends Controller
{
    public const MAX_LISTED = 500;

    /** What a person's pay can be charged to. */
    private const DIMENSIONS = [DimensionValue::COST_CENTRE, DimensionValue::PROJECT, DimensionValue::GRANT];

    public function __construct(
        private readonly StaffScope $scope,
        private readonly Structure $structure,
    ) {}

    public function index(Request $request): Response
    {
        $status = in_array($request->query('status'), [Employee::ACTIVE, Employee::LEFT, 'all'], true) ? (string) $request->query('status') : Employee::ACTIVE;
        $search = trim((string) $request->query('q', ''));
        $names = $this->structure->names();
        $seesPay = $this->scope->organizationWide('finance.payroll.pay.view');
        $today = CarbonImmutable::today()->toDateString();

        $employees = $this->scope->apply(Employee::query(), 'finance.payroll.employees.view')
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search) {
                $like = '%'.mb_strtolower($search).'%';
                $query->where(fn (Builder $query) => $query
                    ->whereRaw('lower(first_name) like ?', [$like])
                    ->orWhereRaw('lower(last_name) like ?', [$like])
                    ->orWhereRaw('lower(employee_number) like ?', [$like]));
            })
            ->when($seesPay, fn (Builder $query) => $query->with(['pay' => fn ($query) => $query->whereDate('effective_from', '<=', $today)->orderByDesc('effective_from')]))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(self::MAX_LISTED)
            ->get();

        return Inertia::render('payroll/employees/index', [
            'employees' => $employees->map(fn (Employee $employee) => [
                'id' => $employee->id,
                'number' => $employee->employee_number,
                'name' => $employee->name(),
                'jobTitle' => $employee->job_title,
                'branch' => $names['branches'][$employee->branch_id] ?? null,
                'department' => $names['departments'][$employee->department_id] ?? null,
                'payBasis' => $employee->pay_basis,
                'status' => $employee->status,
                'source' => $employee->source_app,
                'payMinor' => $seesPay ? $employee->pay->first()?->amount_minor : null,
            ]),
            'filters' => ['q' => $search, 'status' => $status],
            'truncated' => $employees->count() === self::MAX_LISTED,
            'canAdd' => $this->scope->holds('finance.payroll.employees.manage'),
            'seesPay' => $seesPay,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('payroll/employees/create', $this->structure->options());
    }

    public function store(Request $request, Staff $staff, AuditTrail $audit): RedirectResponse
    {
        $validated = $request->validate([
            ...$this->workRules(),
            'pay_basis' => ['required', Rule::in([Employee::MONTHLY, Employee::HOURLY])],
            'hired_on' => ['required', 'date'],
        ]);

        $this->structure->ensureAssignable($validated['branch_id'] ?? null, $validated['department_id'] ?? null, null);
        abort_unless($this->scope->allowsAt('finance.payroll.employees.manage', $validated['branch_id'] ?? null, $validated['department_id'] ?? null), 403, 'You cannot add people there.');

        $employee = $staff->add($validated, $this->user($request));
        $audit->record('employee.added', $employee, $this->user($request), ['hired_on' => $employee->hired_on->toDateString(), 'pay_basis' => $employee->pay_basis]);

        return to_route('payroll.employees.show', $employee)->with('success', "{$employee->name()} is on the payroll as {$employee->employee_number}.");
    }

    public function show(Employee $employee): Response
    {
        abort_unless($this->scope->allows('finance.payroll.employees.view', $employee), 404);
        $names = $this->structure->names();
        $seesPay = $this->scope->organizationWide('finance.payroll.pay.view');
        $managesPay = $employee->isActive() && $this->scope->organizationWide('finance.payroll.pay.manage');

        return Inertia::render('payroll/employees/show', [
            'employee' => [
                'id' => $employee->id,
                'number' => $employee->employee_number,
                'name' => $employee->name(),
                'firstName' => $employee->first_name,
                'lastName' => $employee->last_name,
                'workEmail' => $employee->work_email,
                'jobTitle' => $employee->job_title,
                'branchId' => $employee->branch_id,
                'branch' => $names['branches'][$employee->branch_id] ?? null,
                'departmentId' => $employee->department_id,
                'department' => $names['departments'][$employee->department_id] ?? null,
                'payBasis' => $employee->pay_basis,
                'status' => $employee->status,
                'hiredOn' => $employee->hired_on->toDateString(),
                'leftOn' => $employee->left_on?->toDateString(),
                'source' => $employee->source_app,
            ],
            'pay' => $seesPay ? $employee->pay()->with('creator:id,name')->orderByDesc('effective_from')->get()->map(fn (EmployeePay $pay) => [
                'id' => $pay->id,
                'effectiveFrom' => $pay->effective_from->toDateString(),
                'amountMinor' => $pay->amount_minor,
                'note' => $pay->note,
                'by' => $pay->creator->name,
            ]) : null,
            'components' => $seesPay ? $employee->components()->with('component')->orderByDesc('starts_on')->get()->map(fn (EmployeeComponent $assigned) => [
                'id' => $assigned->id,
                'name' => $assigned->component->name,
                'kind' => $assigned->component->kind,
                'calculation' => $assigned->component->calculation,
                'amountMinor' => $assigned->amount_minor,
                'rateBp' => $assigned->rate_bp,
                'startsOn' => $assigned->starts_on->toDateString(),
                'endsOn' => $assigned->ends_on?->toDateString(),
            ]) : null,
            'paymentDetails' => $seesPay ? ($employee->payment_details ?? []) : null,
            'componentOptions' => $managesPay ? PayComponent::query()->where('active', true)->orderBy('kind')->orderBy('name')->get()->map(fn (PayComponent $component) => [
                'id' => $component->id,
                'name' => $component->name,
                'kind' => $component->kind,
                'calculation' => $component->calculation,
            ]) : [],
            'options' => $this->structure->options(),
            'allocation' => [
                'lines' => $employee->allocationLines()->map(fn ($line) => [
                    'cost_centre_id' => $line->cost_centre_id,
                    'project_id' => $line->project_id,
                    'grant_id' => $line->grant_id,
                    'percent' => $line->percent_bp / 100,
                ])->values(),
                'dimensions' => array_values(array_filter($this->dimensionOptions(), fn (array $kind) => in_array($kind['kind'], self::DIMENSIONS, true))),
            ],
            'can' => [
                'edit' => $employee->isActive() && $this->scope->allows('finance.payroll.employees.manage', $employee),
                'allocate' => $this->scope->allows('finance.payroll.employees.manage', $employee),
                'managePay' => $managesPay,
            ],
        ]);
    }

    public function update(Request $request, Employee $employee, Staff $staff, AuditTrail $audit): RedirectResponse
    {
        abort_unless($this->scope->allows('finance.payroll.employees.view', $employee), 404);
        abort_unless($employee->isActive() && $this->scope->allows('finance.payroll.employees.manage', $employee), 403);

        $rules = ['pay_basis' => ['required', Rule::in([Employee::MONTHLY, Employee::HOURLY])]];
        if (! $employee->isLinked()) {
            $rules = [...$rules, ...$this->workRules(), 'hired_on' => ['required', 'date']];
        }
        $validated = $request->validate($rules);

        if (! $employee->isLinked()) {
            $this->structure->ensureAssignable($validated['branch_id'] ?? null, $validated['department_id'] ?? null, null);
            abort_unless($this->scope->allowsAt('finance.payroll.employees.manage', $validated['branch_id'] ?? null, $validated['department_id'] ?? null), 403);
        }

        $staff->update($employee, $validated);
        $changed = array_values(array_diff(array_keys($employee->getChanges()), ['updated_at']));
        if ($changed !== []) {
            $audit->record('employee.updated', $employee, $this->user($request), ['changed' => $changed]);
        }

        return back()->with('success', 'Saved.');
    }

    /**
     * Where this person's pay is charged from the next run prepared. Finance's own record: it does not
     * change what HR keeps, and applies to linked people too.
     */
    public function allocate(Request $request, Employee $employee, Allocations $allocations): RedirectResponse
    {
        abort_unless($this->scope->allows('finance.payroll.employees.view', $employee), 404);
        abort_unless($this->scope->allows('finance.payroll.employees.manage', $employee), 403);

        // Lines with a share each (RFQ 5.9.10), or the one allocation the page had before: a single line at 100%.
        $rules = ['effective_from' => ['nullable', 'date'], 'lines' => ['nullable', 'array', 'max:20'], 'lines.*.percent' => ['required_with:lines', 'numeric']];
        foreach (array_intersect(DimensionValue::enabledKinds(), self::DIMENSIONS) as $kind) {
            $rules[DimensionValue::column($kind)] = ['nullable', 'uuid', $this->dimensionRule($kind)];
            $rules['lines.*.'.DimensionValue::column($kind)] = ['nullable', 'uuid', $this->dimensionRule($kind)];
        }
        $data = $request->validate($rules);

        $lines = $data['lines'] ?? null;
        if ($lines === null) {
            $single = array_filter(array_intersect_key($data, array_flip(array_map(fn ($kind) => DimensionValue::column($kind), self::DIMENSIONS))));
            $lines = $single === [] ? [] : [$single + ['percent' => 100]];
        }

        $from = isset($data['effective_from']) ? CarbonImmutable::parse($data['effective_from'])->startOfDay() : CarbonImmutable::today();
        $allocations->replace($employee, $lines, $from, $this->user($request));

        return back()->with('success', 'Saved.');
    }

    public function leave(Request $request, Employee $employee, Staff $staff, AuditTrail $audit): RedirectResponse
    {
        abort_unless($this->scope->allows('finance.payroll.employees.view', $employee), 404);
        abort_unless($employee->isActive() && ! $employee->isLinked() && $this->scope->allows('finance.payroll.employees.manage', $employee), 403);

        $validated = $request->validate(['left_on' => ['required', 'date']]);
        $staff->leave($employee, CarbonImmutable::parse($validated['left_on']));
        $audit->record('employee.left', $employee, $this->user($request), ['left_on' => $validated['left_on']]);

        return back()->with('success', "{$employee->name()} is paid up to {$validated['left_on']}.");
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function workRules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'work_email' => ['nullable', 'email', 'max:255'],
            'branch_id' => ['nullable', 'uuid'],
            'department_id' => ['nullable', 'uuid'],
            'job_title' => ['nullable', 'string', 'max:255'],
        ];
    }
}
