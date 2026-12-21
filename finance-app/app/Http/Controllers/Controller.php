<?php

namespace App\Http\Controllers;

use App\Finance\Currencies;
use App\Finance\Money;
use App\Finance\StoredLines;
use App\Models\Account;
use App\Models\Bill;
use App\Models\DimensionValue;
use App\Models\ExchangeRate;
use App\Models\TaxCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Miles\PlatformClient\Tenancy\CurrentTenant;

abstract class Controller
{
    protected function organizationId(): string
    {
        return (string) app(CurrentTenant::class)->id();
    }

    protected function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * An existing row of this organization (validation rule).
     */
    protected function ours(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('organization_id', $this->organizationId());
    }

    /**
     * An open account of this organization, optionally only banks or only non-banks.
     */
    protected function openAccount(?bool $bank = null): Exists
    {
        $rule = $this->ours('accounts')->where('active', true);

        return match ($bank) {
            true => $rule->whereNotNull('bank_kind'),
            false => $rule->whereNull('bank_kind'),
            null => $rule,
        };
    }

    /**
     * Typed amounts per bill, in the payment's currency: the bank's, or else
     * the bills'.
     *
     * @param  array<array-key, mixed>  $typed  bill id => typed amount
     * @return array{0: array<string, int>, 1: string|null} the amounts in minor units, and the currency
     *
     * @throws ValidationException
     */
    protected function billAllocations(array $typed, Account $from): array
    {
        $amounts = [];
        foreach ($typed as $billId => $amount) {
            if (! Str::isUuid((string) $billId)) {
                throw ValidationException::withMessages(['allocations' => 'Unknown bill.']);
            }
            if (is_string($amount) && $amount !== '') {
                $amounts[(string) $billId] = $amount;
            }
        }

        $currency = $from->currency ?? Bill::query()->whereIn('id', array_keys($amounts))->whereNotNull('currency')->value('currency');
        $allocations = [];
        foreach ($amounts as $billId => $amount) {
            $allocations[$billId] = $this->amountIn($amount, $currency, "allocations.{$billId}");
        }

        return [$allocations, $currency];
    }

    /**
     * A typed amount in a currency's minor unit (null: the books').
     *
     * @throws ValidationException when it has more decimals than the currency
     */
    protected function amountIn(string $amount, ?string $currency, string $field = 'amount'): int
    {
        try {
            return Money::toMinor($amount, $currency);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => ($currency ?? Money::currency()).' amounts have '.Money::decimals($currency).' decimals.']);
        }
    }

    /**
     * Validation rules for a document's currency and rate.
     *
     * @return array<string, list<mixed>>
     */
    protected function currencyRules(): array
    {
        return [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'rate' => ['nullable', 'string', Currencies::RATE_RULE],
        ];
    }

    /**
     * A document's currency and rate (null: the books' currency). Without a
     * typed rate, the day's rate from the table.
     *
     * @param  array<string, mixed>  $data
     * @return array{currency: string, rate: string}|null
     *
     * @throws ValidationException
     */
    protected function foreignTerms(array $data, CarbonImmutable $on): ?array
    {
        $currency = strtoupper(trim((string) ($data['currency'] ?? '')));
        if ($currency === '' || $currency === Money::currency()) {
            return null;
        }
        if (! Currencies::enabled()) {
            throw ValidationException::withMessages(['currency' => 'Your plan keeps the books in '.Money::currency().' only.']);
        }
        $currency = Currencies::check($currency);
        $rate = (string) ($data['rate'] ?? '');

        return ['currency' => $currency, 'rate' => $rate === '' ? app(Currencies::class)->rate($currency, $on) : Currencies::normalize($rate)];
    }

    /**
     * Currencies with a rate, latest rate first, for document forms (empty
     * without the plan feature).
     *
     * @return list<array{code: string, rate: string, date: string}>
     */
    protected function currencyOptions(): array
    {
        if (! Currencies::enabled()) {
            return [];
        }

        $options = [];
        foreach (ExchangeRate::query()->orderBy('currency')->orderByDesc('rate_on')->get() as $rate) {
            $options[$rate->currency] ??= ['code' => $rate->currency, 'rate' => Currencies::normalize((string) $rate->rate), 'date' => $rate->rate_on->toDateString()];
        }

        return array_values($options);
    }

    /**
     * An active tax code of this organization for sales or purchases.
     */
    protected function taxCodeRule(string $side): Exists
    {
        return $this->ours('tax_codes')->where('active', true)->where($side === 'sales' ? 'sales' : 'purchases', true);
    }

    /**
     * Active tax codes for a select: [{id, label, rate_bp}].
     *
     * @return list<array{id: string, label: string, rate_bp: int}>
     */
    protected function taxCodeOptions(string $side): array
    {
        return array_values(TaxCode::query()->for($side)->orderBy('code')->get()
            ->map(fn (TaxCode $code) => ['id' => $code->id, 'label' => $code->label(), 'rate_bp' => $code->rate_bp])
            ->all());
    }

    /**
     * The tax codes chosen on validated lines, by id.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return Collection<string, TaxCode>
     */
    protected function chosenTaxCodes(array $lines): Collection
    {
        return TaxCode::query()->whereIn('id', array_filter(array_column($lines, 'tax_code_id')))->get()->keyBy('id');
    }

    /**
     * An active value of the kind, of this organization.
     */
    protected function dimensionRule(string $kind): Exists
    {
        return $this->ours('dimension_values')->where('kind', $kind)->where('active', true);
    }

    /**
     * Validation for lines[*][{kind}_id], for the kinds the organization uses
     * (a kind it has not switched on is not read at all).
     *
     * @return array<string, list<mixed>>
     */
    protected function lineDimensionRules(): array
    {
        $rules = [];
        foreach (DimensionValue::enabledKinds() as $kind) {
            $rules['lines.*.'.DimensionValue::column($kind)] = ['nullable', 'uuid', $this->dimensionRule($kind)];
        }

        return $rules;
    }

    /**
     * The values chosen on a validated line, for the ledger (kind => value).
     *
     * @param  array<string, mixed>  $line
     * @param  Collection<string, DimensionValue>  $values
     * @return array{cost_centre: DimensionValue|null, project: DimensionValue|null, activity: DimensionValue|null, fund: DimensionValue|null, grant: DimensionValue|null}
     */
    protected function lineDimensions(array $line, Collection $values): array
    {
        $chosen = function (string $kind) use ($line, $values): ?DimensionValue {
            $id = $line[DimensionValue::column($kind)] ?? null;

            return is_string($id) ? $values->get($id) : null;
        };

        return [
            DimensionValue::COST_CENTRE => $chosen(DimensionValue::COST_CENTRE),
            DimensionValue::PROJECT => $chosen(DimensionValue::PROJECT),
            DimensionValue::ACTIVITY => $chosen(DimensionValue::ACTIVITY),
            DimensionValue::FUND => $chosen(DimensionValue::FUND),
            DimensionValue::GRANT => $chosen(DimensionValue::GRANT),
            DimensionValue::DEPARTMENT => $chosen(DimensionValue::DEPARTMENT),
            DimensionValue::LOCATION => $chosen(DimensionValue::LOCATION),
            DimensionValue::OUTPUT => $chosen(DimensionValue::OUTPUT),
        ];
    }

    /**
     * Validated journal lines (debit or credit typed in the books' currency)
     * as kept for later posting (App\Finance\StoredLines).
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{account_id: string, debit_minor: int, credit_minor: int, description: string|null, cost_centre_id: string|null, project_id: string|null, activity_id: string|null, fund_id: string|null, grant_id: string|null}>
     */
    protected function storedLines(array $lines): array
    {
        $id = fn (array $line, string $column): ?string => isset($line[$column]) ? (string) $line[$column] : null;

        // One {kind}_id per DimensionValue::KINDS.
        return array_values(array_map(fn (array $line) => [
            'account_id' => (string) $line['account_id'],
            'debit_minor' => ($line['debit'] ?? '') === '' ? 0 : Money::toMinor((string) $line['debit']),
            'credit_minor' => ($line['credit'] ?? '') === '' ? 0 : Money::toMinor((string) $line['credit']),
            'description' => isset($line['description']) ? (string) $line['description'] : null,
            'cost_centre_id' => $id($line, 'cost_centre_id'),
            'project_id' => $id($line, 'project_id'),
            'activity_id' => $id($line, 'activity_id'),
            'fund_id' => $id($line, 'fund_id'),
            'grant_id' => $id($line, 'grant_id'),
            'department_id' => $id($line, 'department_id'),
            'location_id' => $id($line, 'location_id'),
            'output_id' => $id($line, 'output_id'),
        ], $lines));
    }

    /**
     * The dimension values chosen on validated lines, by id.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return Collection<string, DimensionValue>
     */
    protected function chosenDimensions(array $lines): Collection
    {
        return DimensionValue::query()->whereIn('id', StoredLines::dimensionIds($lines))->get()->keyBy('id');
    }

    /**
     * The kinds the organization uses, each with its active values, for selects.
     *
     * @return list<array{kind: string, label: string, options: list<array{id: string, label: string}>}>
     */
    protected function dimensionOptions(bool $closedToo = false): array
    {
        $values = DimensionValue::query()->when(! $closedToo, fn ($query) => $query->where('active', true))->orderBy('code')->get();

        return array_map(fn (string $kind) => [
            'kind' => $kind,
            'label' => DimensionValue::kindLabel($kind),
            'options' => array_values($values->where('kind', $kind)
                ->map(fn (DimensionValue $value) => ['id' => $value->id, 'label' => $value->label()])
                ->all()),
        ], DimensionValue::enabledKinds());
    }

    /**
     * Open accounts for a select: [{id, label, type, requires}], requires naming
     * the dimensions lines on the account must have.
     *
     * @return list<array{id: string, label: string, type: string, currency: string|null, requires: list<string>}>
     */
    protected function accountOptions(?bool $bank = null): array
    {
        $kinds = DimensionValue::enabledKinds();

        return array_values(Account::query()
            ->where('active', true)
            ->when($bank === true, fn ($query) => $query->whereNotNull('bank_kind'))
            ->when($bank === false, fn ($query) => $query->whereNull('bank_kind'))
            ->orderBy('code')
            ->get()
            ->map(fn (Account $account) => [
                'id' => $account->id,
                'label' => $account->label(),
                'type' => $account->type->value,
                'currency' => $account->currency,
                'requires' => array_values(array_filter($kinds, $account->requires(...))),
            ])
            ->all());
    }

    /**
     * A from/to period from the query string (validated), with defaults.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function period(Request $request, CarbonImmutable $defaultFrom): array
    {
        $period = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return [
            isset($period['from']) ? CarbonImmutable::parse($period['from']) : $defaultFrom,
            isset($period['to']) ? CarbonImmutable::parse($period['to']) : CarbonImmutable::today(),
        ];
    }
}
