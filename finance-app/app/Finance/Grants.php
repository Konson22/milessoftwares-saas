<?php

namespace App\Finance;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\Grant;
use App\Models\GrantInstalment;
use App\Models\GrantReceipt;
use App\Models\GrantRecognition;
use App\Models\Journal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grants, accounted for the usual way (IPSAS 23 / IAS 20 / ASC 958):
 *
 * - A grant is an agreement with a donor and a grant dimension value; its
 *   spending is the expense lines tagged with it (or a value under it).
 * - on_spending (conditional or restricted, the default): money received
 *   goes to deferred grant income (a liability). Income is recognised as
 *   eligible spending happens, never beyond the agreed total, by a
 *   recognition run up to a day. Spending ahead of the donor's payments is
 *   recognised too, as grant income receivable (accrued); a later payment
 *   clears that first.
 * - on_receipt (unconditional): income when received; the part not yet
 *   spent stays restricted and is released as it is spent (funds()).
 *
 * A grant may be in the donor's currency: its agreement and schedule are in
 * it, money for it comes through an account in it (or in the books'
 * currency, typed in the grant's at a rate), and the grant's rate is the
 * average of what it received (the usual donor reporting rate; the day's
 * rate until something arrives). Deferred income keeps its value at receipt
 * (not monetary, IAS 21). A refund releases it at the grant's rate and pays
 * at the day's: the difference goes to exchange gains and losses, so
 * nothing is left over. Refunds are negative receipts.
 *
 * A settled grant is closed and its code made inactive. Every receipt,
 * refund and run is a posted journal, its lines tagged with the grant;
 * nothing is attached to past entries automatically.
 */
class Grants
{
    public const PERMISSION = 'finance.grants.manage';

    public function __construct(
        private readonly Ledger $ledger,
        private readonly ChartOfAccounts $chart,
        private readonly Balances $balances,
        private readonly Audit $audit,
        private readonly Currencies $currencies,
    ) {}

    /**
     * A new grant and its grant dimension value (code and title), its
     * agreement in $currency (null: the books').
     *
     * @throws ValidationException when grants are not switched on, or the code is taken
     */
    public function create(Donor $donor, string $code, string $title, int $agreementMinor, ?CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, string $recognition, User $by, ?string $currency = null): Grant
    {
        if (! in_array(DimensionValue::GRANT, DimensionValue::enabledKinds(), true)) {
            throw ValidationException::withMessages(['code' => 'Switch grants on first, under Cost centres & projects.']);
        }
        if (! in_array($recognition, Grant::RECOGNITIONS, true)) {
            throw ValidationException::withMessages(['recognition' => 'Choose how its income is recognised.']);
        }
        if ($currency !== null) {
            if (! Currencies::enabled()) {
                throw ValidationException::withMessages(['currency' => 'Grants in other currencies need the plan feature.']);
            }
            $currency = Currencies::check($currency);
        }

        return DB::transaction(function () use ($donor, $code, $title, $agreementMinor, $startsOn, $endsOn, $recognition, $by, $currency) {
            if (DimensionValue::query()->ofKind(DimensionValue::GRANT)->where('code', $code)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['code' => "A grant coded {$code} exists already."]);
            }

            $value = DimensionValue::query()->create(['kind' => DimensionValue::GRANT, 'code' => $code, 'name' => $title, 'active' => true]);
            $grant = Grant::query()->create([
                'dimension_value_id' => $value->id,
                'donor_id' => $donor->id,
                'currency' => $currency,
                'agreement_minor' => $agreementMinor,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'recognition' => $recognition,
                'created_by' => $by->id,
            ]);
            $this->audit->record('grant.created', $grant, null, ['code' => $code, 'donor' => $donor->name, 'currency' => $currency, 'agreement_minor' => $agreementMinor, 'recognition' => $recognition], $by);

            return $grant;
        });
    }

    /**
     * Money received from the donor into a bank or cash account: Dr the
     * account; Cr grant income (on_receipt), else Cr grant income receivable
     * up to what was earned ahead of payments, the rest deferred.
     *
     * @throws ValidationException
     */
    public function receive(Grant $grant, CarbonImmutable $on, Account $into, int $typedMinor, ?string $reference, User $by, ?string $rate = null): GrantReceipt
    {
        return DB::transaction(function () use ($grant, $on, $into, $typedMinor, $reference, $by, $rate) {
            $locked = $this->open($grant);
            $money = $this->money($locked, $into, $typedMinor, $on, $rate);
            $amountMinor = $money['books'];
            $position = $this->balancesOf($locked);
            $tag = ['grant' => $locked->dimension];

            $lines = [['account' => $into, 'debit' => $amountMinor, 'description' => "From {$locked->donor->name}", 'currency' => $money['currency']] + $tag];
            if ($locked->recognition === Grant::ON_RECEIPT) {
                $lines[] = ['account' => $this->chart->onDemand(Account::GRANT_INCOME), 'credit' => $amountMinor] + $tag;
            } else {
                $clearsAccrued = min($amountMinor, $position['accruedMinor']);
                if ($clearsAccrued > 0) {
                    $lines[] = ['account' => $this->chart->onDemand(Account::ACCRUED_GRANT_INCOME), 'credit' => $clearsAccrued] + $tag;
                }
                if ($amountMinor > $clearsAccrued) {
                    $lines[] = ['account' => $this->chart->onDemand(Account::DEFERRED_GRANT_INCOME), 'credit' => $amountMinor - $clearsAccrued] + $tag;
                }
            }

            $journal = $this->ledger->post($on, mb_substr("Grant {$locked->dimension->code}: received from {$locked->donor->name}", 0, 255), $lines, ['source_type' => Journal::GRANT_RECEIPT, 'source_reference' => $reference], $by);
            $receipt = $this->record($locked, $on, $amountMinor, $money, $reference, $journal, $by);
            $this->audit->record('grant.received', $locked, null, ['amount_minor' => $amountMinor, 'grant_amount_minor' => $money['grant'], 'journal' => $journal->number], $by);

            return $receipt;
        });
    }

    /**
     * Unspent money paid back to the donor from a bank or cash account: at
     * most what is deferred (as spent), or received and not spent (when
     * received). Dr deferred grant income (or grant income) at what it is
     * carried at; Cr the account at the day's value; any difference to
     * exchange gains and losses. Kept as a negative receipt.
     *
     * @throws ValidationException
     */
    public function refund(Grant $grant, CarbonImmutable $on, Account $from, int $typedMinor, ?string $reference, User $by, ?string $rate = null): GrantReceipt
    {
        return DB::transaction(function () use ($grant, $on, $from, $typedMinor, $reference, $by, $rate) {
            $locked = $this->open($grant);
            $money = $this->money($locked, $from, $typedMinor, $on, $rate);
            $position = $this->position($locked, $on);
            $refundable = $locked->recognition === Grant::ON_RECEIPT ? $position['restrictedMinor'] : $position['deferredMinor'];
            $hint = $locked->recognition === Grant::ON_SPENDING ? ' (recognise income up to the day first)' : '';

            if ($locked->currency === null) {
                $carried = $money['books'];
                if ($carried > $refundable) {
                    throw ValidationException::withMessages(['amount' => 'At most '.Money::toMajor($refundable).' of this grant is unspent and can be refunded'.$hint.'.']);
                }
            } else {
                // Released at the grant's own rate; the whole of it when all that is left goes back.
                $grantRate = (string) $position['rate'];
                $refundableInGrant = $refundable === 0 ? 0 : Currencies::fromBooks($refundable, $locked->currency, $grantRate);
                if ($typedMinor > $refundableInGrant) {
                    throw ValidationException::withMessages(['amount' => 'At most '.$locked->currency.' '.Money::toMajor($refundableInGrant, $locked->currency).' of this grant is unspent and can be refunded'.$hint.'.']);
                }
                $carried = $typedMinor === $refundableInGrant ? $refundable : min(Currencies::toBooks($typedMinor, $locked->currency, $grantRate), $refundable);
            }

            $tag = ['grant' => $locked->dimension];
            $lines = [
                ['account' => $this->chart->onDemand($locked->recognition === Grant::ON_RECEIPT ? Account::GRANT_INCOME : Account::DEFERRED_GRANT_INCOME), 'debit' => $carried, 'description' => 'Unspent grant money refunded'] + $tag,
                ['account' => $from, 'credit' => $money['books'], 'description' => "To {$locked->donor->name}", 'currency' => $money['currency']] + $tag,
            ];
            $difference = $carried - $money['books'];
            if ($difference !== 0) {
                $this->chart->ensure();
                // Not tagged: an exchange loss is an expense, and tagged it would count as grant spending.
                $lines[] = ['account' => Account::system(Account::FX), $difference > 0 ? 'credit' : 'debit' => abs($difference), 'description' => 'Exchange difference on the refund'];
            }
            $journal = $this->ledger->post($on, mb_substr("Grant {$locked->dimension->code}: refunded to {$locked->donor->name}", 0, 255), $lines, ['source_type' => Journal::GRANT_RECEIPT, 'source_reference' => $reference], $by);

            $negative = [
                'books' => -$carried,
                'currency' => $money['currency'] === null ? null : ['code' => $money['currency']['code'], 'amount' => -$money['currency']['amount']],
                'rate' => $money['rate'],
                'grant' => $money['grant'] === null ? null : -$money['grant'],
            ];
            $receipt = $this->record($locked, $on, -$carried, $negative, $reference, $journal, $by);
            $this->audit->record('grant.refunded', $locked, null, ['amount_minor' => $carried, 'paid_minor' => $money['books'], 'journal' => $journal->number], $by);

            return $receipt;
        });
    }

    /**
     * Replaces the donor's payment schedule (in the grant's currency).
     * Together at most the agreed total.
     *
     * @param  list<array{due_on: CarbonImmutable, amount_minor: int, note?: string|null}>  $instalments
     *
     * @throws ValidationException
     */
    public function schedule(Grant $grant, array $instalments, User $by): void
    {
        DB::transaction(function () use ($grant, $instalments, $by) {
            $locked = $this->open($grant);
            $total = array_sum(array_column($instalments, 'amount_minor'));
            if ($total > $locked->agreement_minor) {
                throw ValidationException::withMessages(['instalments' => 'The instalments add up to '.Money::toMajor($total, $locked->currency).', more than the agreed '.Money::toMajor($locked->agreement_minor, $locked->currency).'.']);
            }

            $before = GrantInstalment::query()->where('grant_id', $locked->id)->orderBy('due_on')->get(['due_on', 'amount_minor'])
                ->map(fn (GrantInstalment $row) => ['due_on' => $row->due_on->toDateString(), 'amount_minor' => $row->amount_minor])->all();
            GrantInstalment::query()->where('grant_id', $locked->id)->delete();
            usort($instalments, fn (array $a, array $b) => $a['due_on'] <=> $b['due_on']);
            foreach ($instalments as $instalment) {
                GrantInstalment::query()->create(['grant_id' => $locked->id, 'due_on' => $instalment['due_on'], 'amount_minor' => $instalment['amount_minor'], 'note' => $instalment['note'] ?? null]);
            }
            $this->audit->record('grant.schedule_changed', $locked, ['instalments' => $before], ['instalments' => array_map(fn (array $row) => ['due_on' => $row['due_on']->toDateString(), 'amount_minor' => $row['amount_minor']], $instalments)], $by);
        });
    }

    /**
     * The schedule with what was received set against it in date order:
     * each instalment received, part received, due or overdue.
     *
     * @return list<array{id: string, dueOn: string, amountMinor: int, note: string|null, receivedMinor: int, status: string}>
     */
    public function instalments(Grant $grant, CarbonImmutable $today): array
    {
        $left = max($this->balancesOf($grant)['receivedInGrantMinor'], 0);
        $rows = [];
        foreach (GrantInstalment::query()->where('grant_id', $grant->id)->orderBy('due_on')->get() as $instalment) {
            $covered = min($left, $instalment->amount_minor);
            $left -= $covered;
            $rows[] = [
                'id' => $instalment->id,
                'dueOn' => $instalment->due_on->toDateString(),
                'amountMinor' => $instalment->amount_minor,
                'note' => $instalment->note,
                'receivedMinor' => $covered,
                'status' => match (true) {
                    $covered === $instalment->amount_minor => 'received',
                    $instalment->due_on->lt($today) => 'overdue',
                    $covered > 0 => 'part',
                    default => 'due',
                },
            ];
        }

        return $rows;
    }

    /**
     * Closes a settled grant: nothing deferred, nothing due from the donor,
     * and (when received as income) nothing unspent. Its grant code is made
     * inactive, so no new entry is tagged with it.
     *
     * @throws ValidationException
     */
    public function close(Grant $grant, string $note, User $by): Grant
    {
        return DB::transaction(function () use ($grant, $note, $by) {
            $locked = $this->open($grant);
            $position = $this->position($locked);
            $unsettled = $locked->recognition === Grant::ON_RECEIPT
                ? ($position['restrictedMinor'] !== 0 ? Money::toMajor($position['restrictedMinor']).' is unspent: refund it first.' : null)
                : match (true) {
                    $position['deferredMinor'] !== 0 => Money::toMajor($position['deferredMinor']).' is deferred: recognise income up to today, then refund what is unspent.',
                    $position['accruedMinor'] !== 0 => Money::toMajor($position['accruedMinor']).' is still due from the donor.',
                    $position['recognisedMinor'] !== max(0, min($position['spentMinor'], $position['agreementMinor'] ?? PHP_INT_MAX)) => 'Spending is not all recognised: recognise income up to today first.',
                    default => null,
                };
            if ($unsettled !== null) {
                throw ValidationException::withMessages(['grant' => $unsettled]);
            }

            $locked->forceFill(['closed_at' => now(), 'closed_by' => $by->id, 'close_note' => $note])->save();
            $locked->dimension->forceFill(['active' => false])->save();
            $this->audit->record('grant.closed', $locked, null, ['note' => $note], $by);

            return $locked;
        });
    }

    /**
     * Recognises the income of every open on_spending grant up to the day:
     * the eligible spending to date, at most the agreed total (at the
     * grant's rate), less what was recognised already. One journal for the
     * run; nothing posted when nothing changed, so running it again for the
     * same day does nothing.
     *
     * @return list<GrantRecognition>
     *
     * @throws ValidationException when the day is locked, or a grant in another currency has neither money received nor a rate
     */
    public function recognise(CarbonImmutable $asOf, User $by): array
    {
        if ($asOf->greaterThan(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['as_of' => 'Recognise up to today or a day before.']);
        }

        return DB::transaction(function () use ($asOf, $by) {
            $grants = Grant::query()->with(['dimension', 'donor'])->where('recognition', Grant::ON_SPENDING)->whereNull('closed_at')->orderBy('created_at')->lockForUpdate()->get();
            $lines = [];
            $changes = [];
            foreach ($grants as $grant) {
                $position = $this->balancesOf($grant);
                $cap = $this->agreementInBooks($grant, $asOf) ?? throw ValidationException::withMessages(['as_of' => "Grant {$grant->dimension->code} is in {$grant->currency}: add a {$grant->currency} rate under Currencies, or record money received first."]);
                $target = max(0, min($this->spent($grant, $asOf), $cap));
                $delta = $target - $position['recognisedMinor'];
                if ($delta === 0) {
                    continue;
                }

                // Deferred is used first, the rest accrued (and the other way when it falls back).
                $received = $position['receivedMinor'];
                $deferred = max($received - $position['recognisedMinor'], 0) - max($received - $target, 0);
                $accrued = max($target - $received, 0) - max($position['recognisedMinor'] - $received, 0);
                $tag = ['grant' => $grant->dimension];
                foreach ([[Account::DEFERRED_GRANT_INCOME, $deferred], [Account::ACCRUED_GRANT_INCOME, $accrued]] as [$key, $amount]) {
                    if ($amount !== 0) {
                        $lines[] = ['account' => $this->chart->onDemand($key), $amount > 0 ? 'debit' : 'credit' => abs($amount), 'description' => $grant->dimension->label()] + $tag;
                    }
                }
                $lines[] = ['account' => $this->chart->onDemand(Account::GRANT_INCOME), $delta > 0 ? 'credit' : 'debit' => abs($delta), 'description' => $grant->dimension->label()] + $tag;
                $changes[] = [$grant, $delta];
            }

            if ($lines === []) {
                return [];
            }

            $journal = $this->ledger->post($asOf, "Grant income recognised to {$asOf->format('j M Y')}", $lines, ['source_type' => Journal::GRANT_RECOGNITION, 'source_reference' => $asOf->toDateString()], $by);
            $recognitions = [];
            foreach ($changes as [$grant, $delta]) {
                $recognitions[] = GrantRecognition::query()->create(['grant_id' => $grant->id, 'as_of' => $asOf, 'amount_minor' => $delta, 'journal_id' => $journal->id, 'created_by' => $by->id]);
            }
            $this->audit->record('grant.recognised', null, null, ['as_of' => $asOf->toDateString(), 'journal' => $journal->number, 'grants' => count($changes)], $by);

            return $recognitions;
        });
    }

    /**
     * Where a grant stands on a day, in the books' currency: agreed,
     * received, spent (eligible expenses), recognised, deferred, accrued,
     * unspent restricted money and what the agreement leaves to spend. A
     * grant in another currency adds its rate and figures in that currency
     * (agreed, received, spent, left); without a rate yet the books figures
     * that need one are null.
     *
     * @return array{currency: string|null, rate: string|null, agreementMinor: int|null, receivedMinor: int, spentMinor: int, recognisedMinor: int, deferredMinor: int, accruedMinor: int, restrictedMinor: int, remainingMinor: int|null, inGrant: array{agreementMinor: int, receivedMinor: int, spentMinor: int|null, remainingMinor: int|null}|null}
     */
    public function position(Grant $grant, ?CarbonImmutable $asOf = null): array
    {
        $asOf ??= CarbonImmutable::today();
        $balances = $this->balancesOf($grant, $asOf);
        $spent = $this->spent($grant, $asOf);
        $rate = $this->rate($grant, $asOf);
        $agreement = $this->agreementInBooks($grant, $asOf);
        $spentInGrant = $grant->currency === null || $rate === null ? null : Currencies::fromBooks($spent, $grant->currency, $rate);

        return [
            'currency' => $grant->currency,
            'rate' => $rate,
            'agreementMinor' => $agreement,
            'receivedMinor' => $balances['receivedMinor'],
            'spentMinor' => $spent,
            'recognisedMinor' => $balances['recognisedMinor'],
            'deferredMinor' => $balances['deferredMinor'],
            'accruedMinor' => $balances['accruedMinor'],
            // Money received for the grant and not yet spent on it.
            'restrictedMinor' => max($balances['receivedMinor'] - $spent, 0),
            'remainingMinor' => $agreement === null ? null : $agreement - $spent,
            'inGrant' => $grant->currency === null ? null : [
                'agreementMinor' => $grant->agreement_minor,
                'receivedMinor' => $balances['receivedInGrantMinor'],
                'spentMinor' => $spentInGrant,
                'remainingMinor' => $spentInGrant === null ? null : $grant->agreement_minor - $spentInGrant,
            ],
        ];
    }

    /**
     * The donor's report for a period: spending tagged with the grant by
     * expense account, for the period and to its end, in the books' currency
     * and (for a grant in another currency) in the grant's at its rate on the
     * period's last day; with what was received.
     *
     * @return array{rows: list<array{code: string, name: string, periodMinor: int, toDateMinor: int, periodInGrantMinor: int|null, toDateInGrantMinor: int|null}>, position: array<string, mixed>, periodMinor: int, toDateMinor: int, periodInGrantMinor: int|null, toDateInGrantMinor: int|null, receivedInPeriodMinor: int, receivedInPeriodInGrantMinor: int|null}
     */
    public function donorReport(Grant $grant, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $position = $this->position($grant, $to);
        $rate = $position['rate'];
        $inGrant = fn (int $books): ?int => $grant->currency === null || $rate === null ? null : Currencies::fromBooks($books, $grant->currency, $rate);
        $filter = [DimensionValue::GRANT => $grant->dimension_value_id];
        $period = $this->balances->totals($from, $to, false, $filter);
        $toDate = $this->balances->totals(null, $to, false, $filter);

        $rows = [];
        foreach (Account::query()->where('type', AccountType::Expense)->orderBy('code')->get() as $account) {
            $inPeriod = isset($period[$account->id]) ? $period[$account->id]['debits'] - $period[$account->id]['credits'] : 0;
            $cumulative = isset($toDate[$account->id]) ? $toDate[$account->id]['debits'] - $toDate[$account->id]['credits'] : 0;
            if ($inPeriod !== 0 || $cumulative !== 0) {
                $rows[] = ['code' => $account->code, 'name' => $account->name, 'periodMinor' => $inPeriod, 'toDateMinor' => $cumulative, 'periodInGrantMinor' => $inGrant($inPeriod), 'toDateInGrantMinor' => $inGrant($cumulative)];
            }
        }
        $receipts = GrantReceipt::query()->where('grant_id', $grant->id)->whereDate('received_on', '>=', $from)->whereDate('received_on', '<=', $to);
        $periodTotal = array_sum(array_column($rows, 'periodMinor'));
        $toDateTotal = array_sum(array_column($rows, 'toDateMinor'));

        return [
            'rows' => $rows,
            'position' => $position,
            'periodMinor' => $periodTotal,
            'toDateMinor' => $toDateTotal,
            'periodInGrantMinor' => $inGrant($periodTotal),
            'toDateInGrantMinor' => $inGrant($toDateTotal),
            'receivedInPeriodMinor' => (int) (clone $receipts)->sum('amount_minor'),
            'receivedInPeriodInGrantMinor' => $grant->currency === null ? null : (int) (clone $receipts)->sum('grant_amount_minor'),
        ];
    }

    /**
     * Grant funds over a period, in the books' currency. Grants earned as
     * spent: deferred income (negative: due from the donor) at the start,
     * money received, refunded, income recognised, at the end. Grants earned
     * when received (restricted net assets): restricted at the start,
     * contributions, released by spending, restricted at the end.
     *
     * @return array{deferred: list<array<string, int|string>>, restricted: list<array<string, int|string>>}
     */
    public function funds(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $before = $from->subDay();
        $deferred = [];
        $restricted = [];
        foreach (Grant::query()->with(['dimension', 'donor'])->orderBy('created_at')->get() as $grant) {
            $open = $this->balancesOf($grant, $before);
            $close = $this->balancesOf($grant, $to);
            $receipts = GrantReceipt::query()->where('grant_id', $grant->id)->whereDate('received_on', '>=', $from)->whereDate('received_on', '<=', $to);
            $label = ['code' => $grant->dimension->code, 'title' => $grant->dimension->name, 'donor' => $grant->donor->name];

            if ($grant->recognition === Grant::ON_SPENDING) {
                $row = $label + [
                    'openingMinor' => $open['receivedMinor'] - $open['recognisedMinor'],
                    'receivedMinor' => (int) (clone $receipts)->where('amount_minor', '>', 0)->sum('amount_minor'),
                    'refundedMinor' => -(int) (clone $receipts)->where('amount_minor', '<', 0)->sum('amount_minor'),
                    'recognisedMinor' => $close['recognisedMinor'] - $open['recognisedMinor'],
                    'closingMinor' => $close['receivedMinor'] - $close['recognisedMinor'],
                ];
                if (array_filter([$row['openingMinor'], $row['receivedMinor'], $row['refundedMinor'], $row['recognisedMinor'], $row['closingMinor']]) !== []) {
                    $deferred[] = $row;
                }

                continue;
            }

            $opening = max($open['receivedMinor'] - $this->spent($grant, $before), 0);
            $closing = max($close['receivedMinor'] - $this->spent($grant, $to), 0);
            $contributions = (int) (clone $receipts)->sum('amount_minor');
            $row = $label + ['openingMinor' => $opening, 'contributionsMinor' => $contributions, 'releasedMinor' => $opening + $contributions - $closing, 'closingMinor' => $closing];
            if (array_filter([$opening, $contributions, $closing, $row['releasedMinor']]) !== []) {
                $restricted[] = $row;
            }
        }

        return ['deferred' => $deferred, 'restricted' => $restricted];
    }

    /**
     * The grant locked, refused once closed.
     *
     * @throws ValidationException
     */
    private function open(Grant $grant): Grant
    {
        $locked = Grant::query()->with(['dimension', 'donor'])->whereKey($grant->id)->lockForUpdate()->firstOrFail();
        if ($locked->closed_at !== null) {
            throw ValidationException::withMessages(['grant' => "Grant {$locked->dimension->code} is closed."]);
        }

        return $locked;
    }

    /**
     * The grant's rate on a day (books units for one unit of its currency):
     * the average of what it received, else the day's rate; null for a grant
     * in the books' currency, or when there is neither.
     */
    private function rate(Grant $grant, CarbonImmutable $asOf): ?string
    {
        if ($grant->currency === null) {
            return null;
        }
        $balances = $this->balancesOf($grant, $asOf);
        if ($balances['receivedInGrantMinor'] > 0 && $balances['receivedMinor'] > 0) {
            return Currencies::rateOf($balances['receivedMinor'], $balances['receivedInGrantMinor'], $grant->currency);
        }

        try {
            return $this->currencies->rate($grant->currency, $asOf);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * The agreed total in the books' currency (null: no rate for it yet).
     */
    private function agreementInBooks(Grant $grant, CarbonImmutable $asOf): ?int
    {
        if ($grant->currency === null) {
            return $grant->agreement_minor;
        }
        $rate = $this->rate($grant, $asOf);

        return $rate === null ? null : Currencies::toBooks($grant->agreement_minor, $grant->currency, $rate);
    }

    /**
     * An amount typed for the grant: in the grant's currency when it has one
     * (through an account in it, or in the books' currency at the rate), else
     * in the account's. Its books value; the amount kept on the line for an
     * account in another currency; the rate; and the amount in the grant's
     * currency.
     *
     * @return array{books: int, currency: array{code: string, amount: int}|null, rate: string|null, grant: int|null}
     *
     * @throws ValidationException
     */
    private function money(Grant $grant, Account $account, int $typedMinor, CarbonImmutable $on, ?string $rate): array
    {
        if ($account->bank_kind === null) {
            throw ValidationException::withMessages(['account_id' => 'Choose a bank or cash account.']);
        }
        if (($account->currency !== null || $grant->currency !== null) && ! Currencies::enabled()) {
            throw ValidationException::withMessages(['account_id' => 'Other currencies need the plan feature.']);
        }
        if ($typedMinor <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount is more than zero.']);
        }
        if ($grant->currency !== null && $account->currency !== null && $account->currency !== $grant->currency) {
            throw ValidationException::withMessages(['account_id' => "This grant is in {$grant->currency}: use an account in {$grant->currency} or in the books' currency."]);
        }

        $currency = $grant->currency ?? $account->currency;
        if ($currency === null) {
            return ['books' => $typedMinor, 'currency' => null, 'rate' => null, 'grant' => null];
        }

        $rate = $rate === null ? $this->currencies->rate($currency, $on) : Currencies::normalize($rate);
        $books = Currencies::toBooks($typedMinor, $currency, $rate);
        if ($books <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount is too small to record in the books\' currency.']);
        }

        return [
            'books' => $books,
            'currency' => $account->currency === null ? null : ['code' => $account->currency, 'amount' => $typedMinor],
            'rate' => $rate,
            'grant' => $grant->currency === null ? null : $typedMinor,
        ];
    }

    /**
     * @param  array{books: int, currency: array{code: string, amount: int}|null, rate: string|null, grant: int|null}  $money
     */
    private function record(Grant $grant, CarbonImmutable $on, int $amountMinor, array $money, ?string $reference, Journal $journal, User $by): GrantReceipt
    {
        return GrantReceipt::query()->create([
            'grant_id' => $grant->id,
            'received_on' => $on,
            'amount_minor' => $amountMinor,
            'reference' => $reference,
            'currency' => $money['currency']['code'] ?? null,
            'currency_amount_minor' => $money['currency']['amount'] ?? null,
            'exchange_rate' => $money['rate'],
            'grant_amount_minor' => $money['grant'],
            'journal_id' => $journal->id,
            'created_by' => $by->id,
        ]);
    }

    /**
     * From the grant's own records (receipts, recognitions), up to a day
     * (null: all).
     *
     * @return array{receivedMinor: int, receivedInGrantMinor: int, recognisedMinor: int, deferredMinor: int, accruedMinor: int}
     */
    private function balancesOf(Grant $grant, ?CarbonImmutable $asOf = null): array
    {
        $receipts = GrantReceipt::query()->where('grant_id', $grant->id)->when($asOf !== null, fn ($query) => $query->whereDate('received_on', '<=', $asOf));
        $received = (int) (clone $receipts)->sum('amount_minor');
        $receivedInGrant = $grant->currency === null ? $received : (int) (clone $receipts)->sum('grant_amount_minor');
        $recognised = $grant->recognition === Grant::ON_RECEIPT
            ? $received
            : (int) GrantRecognition::query()->where('grant_id', $grant->id)->when($asOf !== null, fn ($query) => $query->whereDate('as_of', '<=', $asOf))->sum('amount_minor');

        return [
            'receivedMinor' => $received,
            'receivedInGrantMinor' => $receivedInGrant,
            'recognisedMinor' => $recognised,
            'deferredMinor' => max($received - $recognised, 0),
            'accruedMinor' => max($recognised - $received, 0),
        ];
    }

    /**
     * Expenses tagged with the grant up to the day (year-end closing left out).
     */
    private function spent(Grant $grant, CarbonImmutable $asOf): int
    {
        $expenses = Account::query()->where('type', AccountType::Expense)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $spent = 0;
        foreach ($this->balances->totals(null, $asOf, false, [DimensionValue::GRANT => $grant->dimension_value_id]) as $accountId => $totals) {
            if (in_array($accountId, $expenses, true)) {
                $spent += $totals['debits'] - $totals['credits'];
            }
        }

        return $spent;
    }
}
