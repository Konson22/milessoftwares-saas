<?php

namespace App\Procurement;

use App\Models\User;
use App\Procurement\Models\Award;
use App\Procurement\Models\FrameworkAgreement;
use App\Procurement\Models\FrameworkItem;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\SourcingItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Framework agreements / long-term arrangements (ADR-0044 Phase 6). A
 * draft is set up (by hand, or from an approved award's prices), then
 * activated by someone other than who prepared it. While active and in
 * date, orders are called off at its prices, never beyond its ceiling.
 */
final class Frameworks
{
    /** @param  array<string, mixed>  $data  title, supplier_id, category_id, currency, starts_on, ends_on, ceiling, terms, items[] */
    public static function save(?FrameworkAgreement $agreement, array $data, User $by): FrameworkAgreement
    {
        if ($agreement !== null && $agreement->status !== 'draft') {
            throw ValidationException::withMessages(['agreement' => 'Only a draft agreement is changed.']);
        }
        $supplier = Suppliers::active((string) ($data['supplier_id'] ?? $agreement?->supplier_id));
        $currency = strtoupper((string) ($data['currency'] ?? $agreement?->currency));
        Money::rate($currency);
        $starts = CarbonImmutable::parse((string) $data['starts_on']);
        $ends = CarbonImmutable::parse((string) $data['ends_on']);
        if ($ends->lt($starts)) {
            throw ValidationException::withMessages(['ends_on' => 'The agreement ends after it starts.']);
        }
        $ceiling = ($data['ceiling'] ?? null) !== null && $data['ceiling'] !== '' ? Money::parse($data['ceiling'], $currency, 'ceiling') : null;
        if ($ceiling !== null && $ceiling <= 0) {
            throw ValidationException::withMessages(['ceiling' => 'The ceiling is above zero, or leave it empty.']);
        }

        return DB::transaction(function () use ($agreement, $data, $by, $supplier, $currency, $starts, $ends, $ceiling) {
            $model = $agreement ?? new FrameworkAgreement(['number' => Numbers::next('framework'), 'status' => 'draft', 'created_by' => $by->id]);
            $model->fill([
                'title' => trim((string) $data['title']), 'supplier_id' => $supplier->id, 'category_id' => ($data['category_id'] ?? null) ?: null,
                'sourcing_event_id' => $data['sourcing_event_id'] ?? $model->sourcing_event_id,
                'currency' => $currency, 'starts_on' => $starts->toDateString(), 'ends_on' => $ends->toDateString(), 'ceiling_minor' => $ceiling,
                'terms' => ($data['terms'] ?? null) ?: null,
            ])->save();
            if (array_key_exists('items', $data)) {
                self::writeItems($model, (array) $data['items']);
            }
            AuditTrail::record($agreement === null ? 'framework.created' : 'framework.updated', $model->load('supplier'), $by, ['supplier' => $supplier->name]);

            return $model;
        });
    }

    /**
     * A draft agreement from an approved award: the awarded supplier, currency and line prices.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromAward(Award $award, array $data, User $by): FrameworkAgreement
    {
        $award->loadMissing(['event', 'quotation.lines']);
        if ($award->status !== 'approved') {
            throw ValidationException::withMessages(['award' => 'Only an approved award becomes an agreement.']);
        }
        $items = SourcingItem::query()->where('sourcing_event_id', $award->sourcing_event_id)->get()->keyBy('id');
        $quotation = $award->quotation;

        return self::save(null, [
            'title' => $data['title'] ?? $award->event->title, 'supplier_id' => $award->supplier_id, 'category_id' => $award->event->category_id,
            'sourcing_event_id' => $award->sourcing_event_id, 'currency' => $quotation->currency,
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'ceiling' => $data['ceiling'] ?? null, 'terms' => $data['terms'] ?? null,
            'items' => $quotation->lines->map(fn ($line) => [
                'kind' => $items[$line->sourcing_item_id]->kind, 'item_type' => 'product', 'description' => $items[$line->sourcing_item_id]->description,
                'specification' => $items[$line->sourcing_item_id]->specification, 'unit' => $items[$line->sourcing_item_id]->unit,
                'unit_price' => Money::major($line->unit_price_minor, $quotation->currency),
            ])->values()->all(),
        ], $by);
    }

    /** Activate a draft: someone other than who prepared it (separation of duties). */
    public static function activate(FrameworkAgreement $agreement, User $by): void
    {
        DB::transaction(function () use ($agreement, $by) {
            $agreement = FrameworkAgreement::query()->lockForUpdate()->findOrFail($agreement->id);
            if ($agreement->status !== 'draft') {
                throw ValidationException::withMessages(['agreement' => 'Only a draft is activated.']);
            }
            if ($agreement->created_by === $by->id) {
                throw ValidationException::withMessages(['agreement' => 'You prepared this agreement: someone else activates it.']);
            }
            if (! $agreement->items()->where('active', true)->exists()) {
                throw ValidationException::withMessages(['items' => 'Price at least one item.']);
            }
            if ($agreement->ends_on->lt(CarbonImmutable::today())) {
                throw ValidationException::withMessages(['ends_on' => 'This agreement has already ended.']);
            }
            $agreement->forceFill(['status' => 'active', 'activated_by' => $by->id, 'activated_at' => now()])->save();
            AuditTrail::record('framework.activated', $agreement, $by);
        });
    }

    public static function terminate(FrameworkAgreement $agreement, string $reason, User $by): void
    {
        if (! in_array($agreement->status, ['draft', 'active'], true) || trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Give the reason; only a draft or active agreement is ended.']);
        }
        DB::transaction(function () use ($agreement, $reason, $by) {
            $agreement->forceFill(['status' => 'terminated', 'status_reason' => trim($reason)])->save();
            AuditTrail::record('framework.terminated', $agreement, $by, ['reason' => $reason]);
        });
    }

    /** Daily: active agreements past their end date expire. */
    public static function expire(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();

        return FrameworkAgreement::query()->where('status', 'active')->whereDate('ends_on', '<', $today->toDateString())
            ->update(['status' => 'expired', 'status_reason' => 'Ended '.$today->toDateString(), 'updated_at' => now()]);
    }

    /** Callable today: active, in date, supplier still active. */
    public static function requireCallable(FrameworkAgreement $agreement, string $field = 'framework_agreement_id'): void
    {
        $today = CarbonImmutable::today();
        if ($agreement->status !== 'active' || $agreement->starts_on->gt($today) || $agreement->ends_on->lt($today)) {
            throw ValidationException::withMessages([$field => "{$agreement->number} is not in force today."]);
        }
        if (! $agreement->supplier->isActive()) {
            throw ValidationException::withMessages([$field => "{$agreement->supplier->name} is {$agreement->supplier->status}."]);
        }
    }

    /**
     * Order lines at the agreement's prices, from [{framework_item_id, quantity, requisition_line_id?}].
     *
     * @param  array<int, mixed>  $lines
     * @return list<array<string, mixed>>
     */
    public static function priceLines(FrameworkAgreement $agreement, array $lines): array
    {
        $items = $agreement->items()->where('active', true)->get()->keyBy('id');
        $priced = [];
        foreach (array_values($lines) as $i => $line) {
            // By item, or (from the order editor) by the line's description; the price is always the agreement's.
            $item = ! is_array($line) ? null : ($items->get($line['framework_item_id'] ?? '')
                ?? $items->first(fn (FrameworkItem $i) => Categories::key($i->description) === Categories::key((string) ($line['description'] ?? ''))));
            if ($item === null) {
                throw ValidationException::withMessages(["lines.{$i}.framework_item_id" => 'Choose an item of this agreement.']);
            }
            $priced[] = [
                'id' => $line['id'] ?? null, 'kind' => $item->kind, 'description' => $item->description, 'unit' => $item->unit,
                'quantity' => $line['quantity'] ?? '', 'unit_price' => Money::major($item->unit_price_minor, $agreement->currency),
                'requisition_line_id' => $line['requisition_line_id'] ?? null,
            ];
        }

        return $priced;
    }

    /** What is ordered under it so far (orders not cancelled), in its currency. */
    public static function used(FrameworkAgreement $agreement, ?string $exceptOrderId = null): int
    {
        return (int) PurchaseOrder::query()->where('framework_agreement_id', $agreement->id)->where('status', '!=', 'cancelled')
            ->when($exceptOrderId !== null, fn ($q) => $q->whereKeyNot($exceptOrderId))->sum('total_minor');
    }

    /** Called inside the order's transaction, with the agreement row locked. */
    public static function requireWithinCeiling(FrameworkAgreement $agreement, PurchaseOrder $order): void
    {
        FrameworkAgreement::query()->lockForUpdate()->find($agreement->id);
        if ($agreement->ceiling_minor !== null && self::used($agreement, $order->id) + $order->total_minor > $agreement->ceiling_minor) {
            $left = max(0, $agreement->ceiling_minor - self::used($agreement, $order->id));
            throw ValidationException::withMessages(['lines' => 'Beyond the agreement ceiling: '.Money::format($left, $agreement->currency).' left.']);
        }
    }

    /** @param  array<int, mixed>  $items */
    private static function writeItems(FrameworkAgreement $agreement, array $items): void
    {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Price at least one item.']);
        }
        $agreement->items()->delete();
        $created = [];
        foreach (array_values($items) as $i => $item) {
            if (! is_array($item) || trim((string) ($item['description'] ?? '')) === '') {
                throw ValidationException::withMessages(["items.{$i}.description" => 'Describe each item.']);
            }
            $type = in_array($item['item_type'] ?? 'product', FrameworkItem::ITEM_TYPES, true) ? ($item['item_type'] ?? 'product') : 'product';
            $parent = isset($item['parent_line']) && $item['parent_line'] !== '' ? ($created[(int) $item['parent_line']] ?? null) : null;
            $created[$i + 1] = FrameworkItem::query()->create([
                'framework_agreement_id' => $agreement->id, 'line_no' => $i + 1,
                'kind' => ($item['kind'] ?? null) === 'service' || in_array($type, ['installation', 'training', 'service'], true) ? 'service' : 'goods',
                'item_type' => $type, 'description' => trim((string) $item['description']), 'specification' => ($item['specification'] ?? null) ?: null,
                'unit' => ($item['unit'] ?? null) ?: null, 'unit_price_minor' => Money::parse($item['unit_price'] ?? '', $agreement->currency, "items.{$i}.unit_price"),
                'attributes' => array_filter((array) ($item['attributes'] ?? []), fn ($v) => $v !== null && $v !== '') ?: null,
                'parent_item_id' => $parent, 'recommended' => filter_var($item['recommended'] ?? false, FILTER_VALIDATE_BOOL),
            ])->id;
        }
    }
}
