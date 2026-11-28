<?php

namespace App\Logbook;

use App\Logbook\Models\AssetExpense;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * What assets cost (ADR-0034 decision 9, §22): the purchase, maintenance
 * work (completed or verified records) and the expenses kept here, each
 * in the currency it was paid in. Amounts in different currencies are
 * never added together or converted: there is no accounting here.
 */
final class AssetCosts
{
    /** @param  array<string, mixed>  $data  spent_on, category, description, amount, currency, supplier, reference */
    public static function addExpense(LogResource $resource, array $data, User $by): AssetExpense
    {
        abort_unless(Gate::forUser($by)->allows('manage-assets'), 403, 'Expenses of an asset are kept by the people who manage assets.');
        $errors = [];
        $on = is_string($data['spent_on'] ?? null) && $data['spent_on'] !== '' ? CarbonImmutable::parse($data['spent_on'])->startOfDay() : null;
        if ($on === null || $on->isFuture()) {
            $errors['spent_on'] = 'Give the day it was paid (not in the future).';
        }
        if (! array_key_exists((string) ($data['category'] ?? ''), AssetExpense::CATEGORIES)) {
            $errors['category'] = 'Choose what it was for.';
        }
        $description = is_string($data['description'] ?? null) ? trim($data['description']) : '';
        if ($description === '') {
            $errors['description'] = 'Say what was paid for.';
        }
        $amount = $data['amount'] ?? null;
        if (! is_numeric($amount) || (float) $amount < 0) {
            $errors['amount'] = 'Give the amount (0 or more).';
        }
        $currency = is_string($data['currency'] ?? null) ? strtoupper(trim($data['currency'])) : '';
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $errors['currency'] = 'Give the currency it was paid in (three letters).';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($resource, $data, $by, $on, $description, $amount, $currency) {
            $expense = AssetExpense::query()->create([
                'resource_id' => $resource->id, 'spent_on' => $on->toDateString(), 'category' => $data['category'],
                'description' => mb_substr($description, 0, 300), 'amount' => round((float) $amount, 2), 'currency' => $currency,
                'supplier' => is_string($data['supplier'] ?? null) && trim($data['supplier']) !== '' ? mb_substr(trim($data['supplier']), 0, 160) : null,
                'reference' => is_string($data['reference'] ?? null) && trim($data['reference']) !== '' ? mb_substr(trim($data['reference']), 0, 80) : null,
                'recorded_by' => $by->id,
            ]);
            AuditTrail::record('resource.expense_added', $resource, $by, [
                'category' => AssetExpense::CATEGORIES[$expense->category], 'amount' => "{$expense->amount} {$currency}", 'on' => $expense->spent_on->toDateString(),
            ]);

            return $expense;
        });
    }

    public static function removeExpense(AssetExpense $expense, User $by): void
    {
        abort_unless(Gate::forUser($by)->allows('manage-assets'), 403);
        $resource = LogResource::query()->findOrFail($expense->resource_id);
        DB::transaction(function () use ($expense, $resource, $by) {
            AuditTrail::record('resource.expense_removed', $resource, $by, [
                'category' => AssetExpense::CATEGORIES[$expense->category] ?? $expense->category, 'amount' => "{$expense->amount} {$expense->currency}",
                'on' => $expense->spent_on->toDateString(), 'description' => $expense->description,
            ]);
            $expense->delete();
        });
    }

    /**
     * Totals per currency, by source, for some assets over a period.
     *
     * @param  list<string>|null  $resourceIds  null: every asset
     * @return array<string, array{purchase: float, maintenance: float, expenses: float, total: float}>
     */
    public static function totals(?array $resourceIds, ?string $from = null, ?string $to = null): array
    {
        $out = [];
        $add = function (string $currency, string $source, float $amount) use (&$out) {
            $out[$currency] ??= ['purchase' => 0.0, 'maintenance' => 0.0, 'expenses' => 0.0, 'total' => 0.0];
            $out[$currency][$source] += $amount;
            $out[$currency]['total'] += $amount;
        };
        $purchases = LogResource::query()->whereNotNull('purchase_cost')->whereNotNull('purchase_currency')
            ->when($resourceIds !== null, fn ($q) => $q->whereIn('id', $resourceIds))
            ->when($from !== null, fn ($q) => $q->whereDate('acquired_on', '>=', $from))
            ->when($to !== null, fn ($q) => $q->whereDate('acquired_on', '<=', $to))
            ->selectRaw('purchase_currency as currency, sum(purchase_cost) as total')->groupBy('purchase_currency')->get();
        foreach ($purchases as $row) {
            $add((string) $row->getAttribute('currency'), 'purchase', (float) $row->getAttribute('total'));
        }
        $work = Maintenance::query()->whereIn('status', ['completed', 'verified'])->whereNotNull('cost')
            ->when($resourceIds !== null, fn ($q) => $q->whereIn('resource_id', $resourceIds))
            ->when($from !== null, fn ($q) => $q->where('completed_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('completed_at', '<', CarbonImmutable::parse($to)->addDay()))
            ->selectRaw('cost_currency as currency, sum(cost) as total')->groupBy('cost_currency')->get();
        foreach ($work as $row) {
            $add((string) $row->getAttribute('currency'), 'maintenance', (float) $row->getAttribute('total'));
        }
        $expenses = AssetExpense::query()
            ->when($resourceIds !== null, fn ($q) => $q->whereIn('resource_id', $resourceIds))
            ->when($from !== null, fn ($q) => $q->whereDate('spent_on', '>=', $from))
            ->when($to !== null, fn ($q) => $q->whereDate('spent_on', '<=', $to))
            ->selectRaw('currency, sum(amount) as total')->groupBy('currency')->get();
        foreach ($expenses as $row) {
            $add((string) $row->getAttribute('currency'), 'expenses', (float) $row->getAttribute('total'));
        }
        ksort($out);
        $rounded = [];
        foreach ($out as $currency => $r) {
            $rounded[$currency] = [
                'purchase' => round($r['purchase'], 2), 'maintenance' => round($r['maintenance'], 2),
                'expenses' => round($r['expenses'], 2), 'total' => round($r['total'], 2),
            ];
        }

        return $rounded;
    }

    /**
     * The cost report: each asset with its totals per currency.
     *
     * @param  array{category?: string|null, from?: string|null, to?: string|null}  $filters
     * @return list<array<string, mixed>>
     */
    public static function report(array $filters): array
    {
        $category = $filters['category'] ?? null;
        $assets = LogResource::query()->where('kind', 'asset')
            ->when($category !== null && $category !== '', fn ($q) => $q->where('category_id', $category))
            ->with('category:id,name')->orderBy('code')->limit(500)->get(['id', 'code', 'name', 'category_id', 'lifecycle_stage']);
        $rows = [];
        foreach ($assets as $asset) {
            $totals = self::totals([$asset->id], $filters['from'] ?? null, $filters['to'] ?? null);
            if ($totals === []) {
                continue;
            }
            $rows[] = ['id' => $asset->id, 'label' => $asset->label(), 'category' => $asset->category?->name, 'stage' => $asset->lifecycle_stage, 'totals' => $totals];
        }

        return $rows;
    }
}
