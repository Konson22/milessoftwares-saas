<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\FuelPrice;
use App\Models\FuelProduct;
use App\Models\MeterReading;
use App\Models\PaymentMethod;
use App\Models\PriceChangeReading;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftSchedule;
use App\Models\Station;
use App\Models\Workspace;
use App\Petrol\Audit;
use App\Petrol\Currencies;
use App\Petrol\Permissions;
use App\Petrol\PrintedDocuments;
use App\Petrol\StationSetup;
use App\Petrol\Tolerances;
use App\Support\Money;
use App\Support\Volume;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Access\CurrentAccess;

class SettingsController extends Controller
{
    use WorksInBranch;

    public function index(Request $request): Response
    {
        $branchId = $this->branchId();
        $station = Station::query()->where('branch_id', $branchId)->first();

        return Inertia::render('settings/index', [
            'section' => $request->string('section')->toString() ?: 'station',
            'station' => $station === null ? null : [
                'code' => $station->code,
                'collectionMode' => $station->collection_mode,
                'salesEntry' => $station->sales_entry,
                'lowStockPercent' => $station->low_stock_percent,
                'hours' => $station->hours,
                'notes' => $station->notes,
                'active' => $station->active,
                'main' => $station->is_main,
                'sharedPumps' => $station->shared_pumps,
                'dispenseDuringReceiving' => $station->dispense_during_receiving,
                'waterAlertMm' => $station->water_alert_mm,
                'calibrationIntervalDays' => $station->calibration_interval_days,
                'operations' => [
                    'fuel' => $station->runs('fuel'),
                    'service' => $station->runs('service'),
                    'store' => $station->runs('store'),
                ],
            ],
            'schedules' => ShiftSchedule::query()->where('branch_id', $branchId)->orderBy('starts_at')->get()->map(fn (ShiftSchedule $schedule) => [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'startsAt' => $schedule->starts_at,
                'endsAt' => $schedule->ends_at,
                'crossesMidnight' => $schedule->crossesMidnight(),
                'active' => $schedule->active,
            ]),
            'products' => FuelProduct::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'prices' => FuelPrice::query()->with('product')->where('branch_id', $branchId)->whereNull('effective_to')->get()->map(fn (FuelPrice $price) => [
                'product' => $price->product->name,
                'priceMinor' => $price->selling_price_minor,
                'currency' => $price->currency,
            ]),
            // While a shift is open a price change reads the meters of that grade (G1).
            'shiftNozzles' => $this->shiftNozzles($branchId),
            'methods' => PaymentMethod::query()->where('branch_id', $branchId)->orderBy('name')->get()->map(fn (PaymentMethod $method) => [
                'id' => $method->id,
                'name' => $method->name,
                'kind' => $method->kind,
                'active' => $method->active,
            ]),
            'accessUrl' => $request->getSchemeAndHttpHost().'/members',
            'currencies' => app(Currencies::class)->accepted($branchId),
            'tolerances' => $station === null ? null : $this->tolerancesForm($station),
            'canTolerances' => $this->canSetTolerances(),
            'branding' => $this->brandingForm(),
            'canBrand' => $this->canSetTolerances(),
        ]);
    }

    /**
     * Nozzles on the open shift, with the grade and the last meter the shift knows.
     *
     * @return list<array{id: string, code: string, productId: string, lastLitres: string}>
     */
    private function shiftNozzles(string $branchId): array
    {
        $shift = Station::billsOnlyAt($branchId) ? Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->first() : null;
        if ($shift === null) {
            return [];
        }
        $rows = [];
        foreach (MeterReading::query()->with('nozzle')->where('shift_id', $shift->id)->where('kind', MeterReading::OPENING)->get() as $opening) {
            $last = max(
                (int) $opening->reading_milli,
                (int) PriceChangeReading::query()->where('shift_id', $shift->id)->where('nozzle_id', $opening->nozzle_id)->max('reading_milli'),
                (int) ShiftAssignment::query()->where('shift_id', $shift->id)->where('nozzle_id', $opening->nozzle_id)->max('opening_milli'),
            );
            $rows[] = [
                'id' => $opening->nozzle_id,
                'code' => $opening->nozzle->code,
                'productId' => $opening->nozzle->fuel_product_id,
                'lastLitres' => Volume::toLitres($last),
            ];
        }

        return $rows;
    }

    /**
     * How large a difference the station accepts before it becomes an
     * exception. Owner or organisation-wide managers only: widening a
     * tolerance stops exceptions being raised, so a station manager does not
     * set it for their own station. Every change is audited with before and
     * after values.
     */
    public function tolerances(Request $request, Audit $audit): RedirectResponse
    {
        abort_unless($this->canSetTolerances(), 403);
        $validated = $request->validate([
            'fuel_litres' => ['required', Volume::rule()],
            'fuel_percent' => ['required', 'numeric', 'min:0', 'max:10'],
            'meter_gap_litres' => ['required', Volume::rule()],
            'dip_litres' => ['required', Volume::rule()],
            'dip_percent' => ['required', 'numeric', 'min:0', 'max:10'],
            'delivery_litres' => ['required', Volume::rule()],
            'delivery_percent' => ['required', 'numeric', 'min:0', 'max:10'],
            'reversals_per_shift' => ['required', 'integer', 'min:0', 'max:100'],
            'cash' => ['array'],
            'cash.*' => ['nullable', Money::anyRule()],
            'bag' => ['array'],
            'bag.*' => ['nullable', Money::anyRule()],
        ]);
        $station = Station::query()->where('branch_id', $this->branchId())->firstOrFail();
        $before = $station->tolerances;
        $station->update(['tolerances' => Tolerances::fromInput($validated)]);
        $audit->record($this->member($request), 'station.tolerances', $station, ['tolerances' => $before], ['tolerances' => $station->tolerances], $station->branch_id);

        return back()->with('success', 'Tolerances saved. They apply to differences found from now on.');
    }

    /**
     * The logo and company details printed on quotations, invoices and
     * receipts. One set for the whole workspace, so the same people who set
     * tolerances (owner or organisation-wide managers) change it.
     */
    public function branding(Request $request, Audit $audit): RedirectResponse
    {
        abort_unless($this->canSetTolerances(), 403);
        $validated = $request->validate([
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'remove_logo' => ['boolean'],
            'address' => ['nullable', 'string', 'max:300'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:150'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'document_footer' => ['nullable', 'string', 'max:500'],
        ]);

        $workspace = Workspace::current();
        abort_if($workspace === null, 404);
        $before = $workspace->only(['logo_path', 'address', 'phone', 'email', 'tax_id', 'document_footer']);

        $old = $workspace->logo_path;
        $path = $old;
        if ($request->hasFile('logo')) {
            $path = $request->file('logo')->store('branding/'.$workspace->organization_id, PrintedDocuments::LOGO_DISK);
        } elseif ($request->boolean('remove_logo')) {
            $path = null;
        }

        $workspace->forceFill([
            'logo_path' => $path,
            'address' => $this->text($validated['address'] ?? null),
            'phone' => $this->text($validated['phone'] ?? null),
            'email' => $this->text($validated['email'] ?? null),
            'tax_id' => $this->text($validated['tax_id'] ?? null),
            'document_footer' => $this->text($validated['document_footer'] ?? null),
        ])->save();

        if (is_string($old) && $old !== $path) {
            Storage::disk(PrintedDocuments::LOGO_DISK)->delete($old);
        }
        $audit->record($this->member($request), 'settings.branding', $workspace, $before, $workspace->only(array_keys($before)), null);

        return back()->with('success', 'Document details saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function brandingForm(): array
    {
        $workspace = Workspace::current();

        return [
            'name' => $workspace?->display_name,
            'logoUrl' => $workspace?->logo_path === null ? null : route('branding.logo', ['v' => substr(md5((string) $workspace->logo_path), 0, 8)]),
            // Printed when petrol has no logo of its own: the one set in the business's general settings.
            'businessLogoUrl' => app(PrintedDocuments::class)->businessLogoUrl(),
            'address' => $workspace?->address,
            'phone' => $workspace?->phone,
            'email' => $workspace?->email,
            'taxId' => $workspace?->tax_id,
            'footer' => $workspace?->document_footer,
        ];
    }

    private function canSetTolerances(): bool
    {
        $access = app(CurrentAccess::class)->get();

        return $access !== null && ($access->isOwner || $access->allowsIn(Permissions::STATIONS_MANAGE));
    }

    /**
     * @return array<string, mixed>
     */
    private function tolerancesForm(Station $station): array
    {
        $values = Tolerances::from($station->tolerances)->toArray();

        return [
            'fuel_litres' => Volume::toLitres($values['fuel_milli']),
            'fuel_percent' => number_format($values['fuel_bps'] / 100, 2, '.', ''),
            'meter_gap_litres' => Volume::toLitres($values['meter_gap_milli']),
            'dip_litres' => Volume::toLitres($values['dip_milli']),
            'dip_percent' => number_format($values['dip_bps'] / 100, 2, '.', ''),
            'delivery_litres' => Volume::toLitres($values['delivery_milli']),
            'delivery_percent' => number_format($values['delivery_bps'] / 100, 2, '.', ''),
            'reversals_per_shift' => $values['reversals_per_shift'],
            'bag' => collect($values['bag_minor'])->map(fn (int $minor, string $code) => number_format($minor / (10 ** Money::decimals($code)), Money::decimals($code), '.', ''))->all(),
            'cash' => collect($values['cash_minor'])->map(fn (int $minor, string $code) => number_format($minor / (10 ** Money::decimals($code)), Money::decimals($code), '.', ''))->all(),
        ];
    }

    public function save(Request $request, StationSetup $setup): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'collection_mode' => ['required', Rule::in([Station::ATTENDANT, Station::CASHIER, Station::BOTH])],
            'low_stock_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'hours' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
            'active' => ['boolean'],
            'water_alert_mm' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'calibration_interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'sales_entry' => ['sometimes', Rule::in(Station::SALES_ENTRIES)],
        ]);

        $station = $setup->saveStation($this->branchId(), [
            'code' => strtoupper(trim($validated['code'])),
            'collection_mode' => $validated['collection_mode'],
            'low_stock_percent' => (int) $validated['low_stock_percent'],
            'hours' => $this->text($validated['hours'] ?? null),
            'notes' => $this->text($validated['notes'] ?? null),
            'active' => (bool) ($validated['active'] ?? true),
            ...(isset($validated['sales_entry']) ? ['sales_entry' => $validated['sales_entry']] : []),
            ...($request->has('shared_pumps') ? ['shared_pumps' => $request->boolean('shared_pumps')] : []),
            ...($request->has('dispense_during_receiving') ? ['dispense_during_receiving' => $request->boolean('dispense_during_receiving')] : []),
            ...($request->has('water_alert_mm') ? ['water_alert_mm' => isset($validated['water_alert_mm']) ? (int) $validated['water_alert_mm'] : null] : []),
            ...($request->has('calibration_interval_days') ? ['calibration_interval_days' => isset($validated['calibration_interval_days']) ? (int) $validated['calibration_interval_days'] : null] : []),
            ...($request->boolean('operations_form') ? ['operations' => [
                'fuel' => $request->boolean('op_fuel'),
                'service' => $request->boolean('op_service'),
                'store' => $request->boolean('op_store'),
            ]] : []),
        ], $this->member($request));

        return back()->with('success', "Station {$station->code} saved.");
    }

    public function schedule(Request $request, StationSetup $setup): RedirectResponse
    {
        $validated = $this->scheduleInput($request);
        $setup->saveSchedule($this->branchId(), $validated['name'], $validated['starts_at'], $validated['ends_at'], (bool) ($validated['active'] ?? true), null);

        return back()->with('success', 'Shift schedule added.');
    }

    public function updateSchedule(Request $request, ShiftSchedule $schedule, StationSetup $setup): RedirectResponse
    {
        $this->ensureHere($schedule->branch_id);
        $validated = $this->scheduleInput($request);
        $setup->saveSchedule($schedule->branch_id, $validated['name'], $validated['starts_at'], $validated['ends_at'], (bool) ($validated['active'] ?? true), $schedule);

        return back()->with('success', 'Shift schedule saved.');
    }

    public function price(Request $request, StationSetup $setup): RedirectResponse
    {
        $this->station();
        $validated = $request->validate([
            'fuel_product_id' => ['required', 'uuid'],
            'selling_price' => ['required', Money::anyRule()],
            'currency' => ['nullable', Rule::in(app(Currencies::class)->acceptedCodes($this->branchId()))],
            'readings' => ['nullable', 'array'],
            'readings.*.nozzle_id' => ['required', 'uuid'],
            'readings.*.reading' => ['nullable', 'string', 'max:20'],
        ]);
        $product = FuelProduct::query()->whereKey($validated['fuel_product_id'])->where('active', true)->firstOrFail();
        $readings = [];
        foreach ($validated['readings'] ?? [] as $row) {
            if (($row['reading'] ?? '') === '' || $row['reading'] === null) {
                continue;
            }
            try {
                $readings[$row['nozzle_id']] = Volume::toMilli($row['reading']);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['readings' => $e->getMessage()]);
            }
        }
        $setup->setPrice($this->branchId(), $product, Money::input($validated['selling_price'], $validated['currency'] ?? null, 'selling_price'), $this->member($request), $validated['currency'] ?? null, $readings);

        return back()->with('success', "Price for {$product->name} saved.");
    }

    public function payment(Request $request, PaymentMethod $method): RedirectResponse
    {
        $this->ensureHere($method->branch_id);
        $validated = $request->validate(['active' => ['required', 'boolean']]);
        $method->forceFill(['active' => $validated['active']])->save();

        return back()->with('success', $method->name.' '.($method->active ? 'enabled' : 'disabled').'.');
    }

    /**
     * @return array{name: string, starts_at: string, ends_at: string, active?: bool}
     */
    private function scheduleInput(Request $request): array
    {
        /** @var array{name: string, starts_at: string, ends_at: string, active?: bool} $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'starts_at' => ['required', 'string', 'max:5'],
            'ends_at' => ['required', 'string', 'max:5'],
            'active' => ['boolean'],
        ]);

        return $validated;
    }
}
