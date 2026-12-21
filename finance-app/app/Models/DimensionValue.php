<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Miles\PlatformClient\Tenancy\BelongsToTenant;

/**
 * A value of a dimension (a cost centre, a project, an activity, a fund, a
 * grant), set on journal lines to report income and spending by what it was
 * for. Never deleted once used; made inactive. A value may roll up into a
 * parent of the same kind, and may be valid only between two dates.
 *
 * Cost centres and projects are always available; the other kinds only once
 * the organization switches them on (enabledKinds()).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $kind
 * @property string $code
 * @property string $name
 * @property string|null $manager the person responsible (a project's manager)
 * @property bool $active
 * @property string|null $parent_id
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 */
class DimensionValue extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const COST_CENTRE = 'cost_centre';

    public const PROJECT = 'project';

    public const ACTIVITY = 'activity';

    public const FUND = 'fund';

    public const GRANT = 'grant';

    public const DEPARTMENT = 'department';

    public const LOCATION = 'location';

    /** What the money delivers: a programme output or deliverable. */
    public const OUTPUT = 'output';

    /** Every kind, in the order they are shown; each has a journal_lines.{kind}_id column. */
    public const KINDS = [self::COST_CENTRE, self::PROJECT, self::ACTIVITY, self::FUND, self::GRANT, self::DEPARTMENT, self::LOCATION, self::OUTPUT];

    /** Kinds an organization switches on when it needs them. */
    public const OPTIONAL = [self::ACTIVITY, self::FUND, self::GRANT, self::DEPARTMENT, self::LOCATION, self::OUTPUT];

    private const LABELS = [
        self::COST_CENTRE => 'Cost centre',
        self::PROJECT => 'Project',
        self::ACTIVITY => 'Activity',
        self::FUND => 'Fund',
        self::GRANT => 'Grant',
        self::DEPARTMENT => 'Department',
        self::LOCATION => 'Location',
        self::OUTPUT => 'Output',
    ];

    protected $guarded = ['organization_id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
        ];
    }

    /**
     * "ADM · Administration".
     */
    public function label(): string
    {
        return "{$this->code} · {$this->name}";
    }

    /**
     * Whether entries dated on the day may use it.
     */
    public function validOn(CarbonImmutable $day): bool
    {
        return ($this->starts_on === null || ! $day->lt($this->starts_on))
            && ($this->ends_on === null || ! $day->gt($this->ends_on));
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * The journal line column that holds this kind.
     */
    public static function column(string $kind): string
    {
        return "{$kind}_id";
    }

    /**
     * The JournalLine relation for this kind (costCentre, project, ...).
     */
    public static function relation(string $kind): string
    {
        return Str::camel($kind);
    }

    public static function kindLabel(string $kind): string
    {
        return self::LABELS[$kind] ?? Str::headline($kind);
    }

    /**
     * The kinds this organization uses: cost centres, projects, and the
     * optional kinds it switched on.
     *
     * @return list<string>
     */
    public static function enabledKinds(): array
    {
        $on = Workspace::current()->dimensions ?? [];

        return array_values(array_filter(self::KINDS, fn (string $kind) => ! in_array($kind, self::OPTIONAL, true) || in_array($kind, $on, true)));
    }

    /**
     * The value and every value under it, for reports that roll up.
     *
     * @return list<string>
     */
    public static function withDescendants(string $id): array
    {
        $ids = [$id];
        $level = [$id];
        // Parents are checked against cycles when set; the depth cap is a guard only.
        for ($depth = 0; $level !== [] && $depth < 20; $depth++) {
            $level = self::query()->whereIn('parent_id', $level)->pluck('id')->map(fn ($id) => (string) $id)->diff($ids)->values()->all();
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOfKind(Builder $query, string $kind): void
    {
        $query->where('kind', $kind);
    }
}
