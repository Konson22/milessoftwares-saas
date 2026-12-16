<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\WithholdingRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Withholding tax on supplier payments, the usual way: the organization
 * deducts a rate from what it pays a supplier and owes it to the tax
 * authority (Withholding tax payable, 2220). Rates are set by the
 * organization (none are built in), each with the dates it applies.
 * A supplier may have a usual rate, offered on their payment requests.
 * Paying the authority is an ordinary payment request against 2220.
 */
class Withholding
{
    public const PERMISSION = 'finance.tax.manage';

    public function __construct(private readonly Audit $audit) {}

    /**
     * @throws ValidationException when the rate cannot be used on that payment
     */
    public static function check(WithholdingRate $rate, ?string $currency, CarbonImmutable $on): void
    {
        if ($currency !== null) {
            // shortcut: withholding in the books' currency only; foreign payments would need the tax converted.
            throw ValidationException::withMessages(['withholding_rate_id' => 'Tax is withheld only from payments in the books\' currency.']);
        }
        if (! $rate->appliesOn($on)) {
            throw ValidationException::withMessages(['withholding_rate_id' => "{$rate->label()} does not apply on {$on->format('j M Y')}."]);
        }
    }

    /**
     * @param  array{code: string, name: string, rate_bp?: int, starts_on: string|null, ends_on: string|null, active: bool}  $data
     */
    public function save(?WithholdingRate $rate, array $data, User $by): WithholdingRate
    {
        return DB::transaction(function () use ($rate, $data, $by) {
            $before = $rate?->only(array_keys($data));
            if ($rate !== null) {
                // Its rate is part of what was withheld: a new rate is a new code.
                unset($data['rate_bp']);
            }
            $rate ??= new WithholdingRate;
            $rate->fill($data)->save();
            $this->audit->record($before === null ? 'withholding_rate.created' : 'withholding_rate.updated', $rate, $before, $rate->only(array_keys($data)), $by);

            return $rate;
        });
    }

    /**
     * Tax withheld from payments in a period, by supplier, with what is
     * owed to the authority (the 2220 balance at the end of the period).
     *
     * @return array{rows: list<array{paymentId: string, number: string, paidOn: string, supplier: string, rate: string, grossMinor: int, withheldMinor: int, netMinor: int}>, withheldMinor: int, owedMinor: int}
     */
    public function report(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = array_values(SupplierPayment::query()->with(['supplier', 'withholdingRate'])->where('withheld_minor', '>', 0)
            ->whereDate('paid_on', '>=', $from)->whereDate('paid_on', '<=', $to)->orderBy('paid_on')->orderBy('number')->get()
            ->map(fn (SupplierPayment $payment) => [
                'paymentId' => $payment->id,
                'number' => $payment->number,
                'paidOn' => $payment->paid_on->toDateString(),
                'supplier' => $payment->supplier->name,
                'rate' => $payment->withholdingRate?->label() ?? '',
                'grossMinor' => $payment->amount_minor,
                'withheldMinor' => $payment->withheld_minor,
                'netMinor' => $payment->amount_minor - $payment->withheld_minor,
            ])->all());
        $account = Account::query()->where('system_key', Account::WITHHOLDING)->first();
        $owed = $account === null ? 0 : (int) $account->lines()->whereHas('journal', fn ($query) => $query->whereDate('entry_date', '<=', $to))
            ->selectRaw('coalesce(sum(credit_minor), 0) - coalesce(sum(debit_minor), 0) as owed')->value('owed');

        return ['rows' => $rows, 'withheldMinor' => array_sum(array_column($rows, 'withheldMinor')), 'owedMinor' => $owed];
    }
}
