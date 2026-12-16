<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use App\Procurement\PolicyProfiles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One sourcing engine for every competitive method: draft →
 * (pending_approval when a rule asks) → issued → closed → evaluation →
 * awarded / cancelled. Criteria are fixed once issued; quotations are
 * fixed once closed; sealed events hide prices until closed.
 *
 * @property string $id
 * @property string $number
 * @property string $requisition_id
 * @property string $method
 * @property string $title
 * @property bool $sealed
 * @property string $status
 * @property string $created_by
 * @property CarbonImmutable $quotes_due_at
 * @property array<string, mixed>|null $policy_snapshot the policy when issued (ADR-0041 D2)
 * @property string|null $late_policy
 * @property string|null $category_id what the event buys (ADR-0041 D7)
 * @property string|null $evaluation_method lowest_compliant, weighted or technical_then_financial (ADR-0041 D5)
 * @property int|null $financial_weight
 * @property numeric-string|null $min_technical_score
 * @property CarbonImmutable|null $bids_opened_at
 * @property string|null $bids_opened_by
 * @property string|null $committee_id the evaluation committee (ADR-0041 D6)
 * @property string|null $policy_profile_id the policy profile it follows (ADR-0041 D10)
 * @property list<array{user_id: string, name: string, role: string}>|null $committee_snapshot its members when issued
 * @property int $round 1, then one more per round of revised offers (ADR-0044)
 * @property string $visibility invited or open (published to every supplier that may compete)
 * @property CarbonImmutable|null $questions_due_at
 * @property string|null $pool_id the dynamic supplier pool it draws on (ADR-0044 Phase 5)
 * @property-read Requisition $requisition
 */
class SourcingEvent extends Model
{
    use TenantModel;

    /** Methods that go through sourcing. Direct purchase goes straight to an order. */
    public const METHODS = ['rfq', 'rfp', 'tender', 'single_source'];

    /** Every method an order or plan item may name. */
    public const ALL_METHODS = ['direct', 'rfq', 'rfp', 'tender', 'single_source', 'framework'];

    public const STATUSES = ['draft', 'pending_approval', 'issued', 'closed', 'evaluation', 'awarded', 'cancelled'];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'policy_snapshot' => 'array',
            'committee_snapshot' => 'array',
            'bids_opened_at' => 'immutable_datetime',
            'quotes_due_at' => 'immutable_datetime',
            'required_by' => 'immutable_date',
            'issued_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'sealed' => 'boolean',
            'round' => 'integer',
            'questions_due_at' => 'immutable_datetime',
            'auction_starts_at' => 'immutable_datetime',
            'auction_ends_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<Clarification, $this> */
    public function clarifications(): HasMany
    {
        return $this->hasMany(Clarification::class)->orderBy('created_at');
    }

    /** @return HasMany<Addendum, $this> */
    public function addenda(): HasMany
    {
        return $this->hasMany(Addendum::class)->orderBy('number');
    }

    /** Prices may be shown: unsealed, or no longer taking quotations. */
    /**
     * Prices are readable when the event is not sealed, or (ADR-0041 D4) once
     * its sealed bids have been opened, which only happens after closing.
     */
    public function pricesOpen(): bool
    {
        return ! $this->sealed || $this->bids_opened_at !== null;
    }

    /**
     * The policy in force when the event was issued (ADR-0041 D2); before
     * issue, or for events issued before snapshots existed, today's rules:
     * the organization's, with its policy profile's changes (D10).
     *
     * @return array{min_quotations: int, method_limits: array<string, mixed>, allow_self_approval: bool, late_policy: string, committee_required: bool, conflict_declaration: bool, profile: string|null}
     */
    public function policy(): array
    {
        $rules = PolicyProfiles::effective(PolicyProfiles::of($this));
        $now = [...$rules, 'committee_required' => in_array($this->method, $rules['committee_methods'], true)];

        $fixed = (array) ($this->policy_snapshot ?? []);

        return [
            'min_quotations' => (int) ($fixed['min_quotations'] ?? $now['min_quotations']),
            'method_limits' => (array) ($fixed['method_limits'] ?? $now['method_limits']),
            'allow_self_approval' => (bool) ($fixed['allow_self_approval'] ?? $now['allow_self_approval']),
            'late_policy' => (string) ($fixed['late_policy'] ?? $now['late_policy']),
            // ADR-0041 D6; events issued before committees existed needed neither.
            'committee_required' => (bool) ($fixed === [] ? $now['committee_required'] : ($fixed['committee_required'] ?? false)),
            'conflict_declaration' => (bool) ($fixed === [] ? $now['conflict_declaration'] : ($fixed['conflict_declaration'] ?? false)),
            'profile' => $fixed === [] ? $now['profile'] : (isset($fixed['profile']) ? (string) $fixed['profile'] : null),
        ];
    }

    /** @return BelongsTo<Requisition, $this> */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }

    /** @return HasMany<SourcingItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SourcingItem::class)->orderBy('line_no');
    }

    /** @return BelongsToMany<Supplier, $this> */
    public function invited(): BelongsToMany
    {
        return $this->belongsToMany(Supplier::class, 'sourcing_invitations')->withPivot('revision_round')->withTimestamps();
    }

    /** @return HasMany<EvaluationCriterion, $this> */
    public function criteria(): HasMany
    {
        return $this->hasMany(EvaluationCriterion::class)->orderBy('sort');
    }

    /** @return HasMany<Quotation, $this> */
    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    /** @return BelongsTo<Committee, $this> */
    public function committee(): BelongsTo
    {
        return $this->belongsTo(Committee::class);
    }

    /** @return HasMany<ConflictDeclaration, $this> */
    public function declarations(): HasMany
    {
        return $this->hasMany(ConflictDeclaration::class)->orderBy('user_name');
    }

    /**
     * Who evaluates (ADR-0041 D6): the members copied at issue, or, before
     * issue, the committee's current members; empty without a committee.
     *
     * @return list<array{user_id: string, name: string, role: string}>
     */
    public function committeeMembers(): array
    {
        if ($this->committee_snapshot !== null) {
            return $this->committee_snapshot;
        }
        if ($this->committee_id === null) {
            return [];
        }

        return array_values(CommitteeMember::query()->where('committee_id', $this->committee_id)->orderBy('user_name')->get()
            ->map(fn (CommitteeMember $m) => ['user_id' => $m->user_id, 'name' => $m->user_name, 'role' => $m->role])->all());
    }

    /** @return HasMany<Award, $this> */
    public function awards(): HasMany
    {
        return $this->hasMany(Award::class)->latest();
    }
}
