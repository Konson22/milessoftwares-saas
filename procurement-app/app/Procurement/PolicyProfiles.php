<?php

namespace App\Procurement;

use App\Models\User;
use App\Models\Workspace;
use App\Procurement\Models\PolicyProfile;
use App\Procurement\Models\Requisition;
use App\Procurement\Models\SourcingEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Procurement policy profiles (ADR-0041 D10): the organization's rules,
 * changed for some funding. An event follows the profile it was created
 * with (matched by the requisition's funding reference, or chosen), and
 * the rules in force are copied into its snapshot at issue (D2).
 *
 * RFP and tender are always sealed; the organization or a profile may seal
 * more methods. Self-approval stays the organization's choice: a profile
 * cannot loosen separation of duties.
 */
final class PolicyProfiles
{
    /** Methods that are always sealed. */
    public const ALWAYS_SEALED = ['rfp', 'tender'];

    /** What a profile may change. */
    public const KEYS = ['min_quotations', 'method_limits', 'late_policy', 'committee_methods', 'require_conflict_declaration', 'sealed_methods'];

    public static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }

    /** @return Collection<int, PolicyProfile> */
    public static function all(bool $activeOnly = false): Collection
    {
        return PolicyProfile::query()->when($activeOnly, fn ($q) => $q->where('active', true))->orderBy('name')->get();
    }

    public static function active(string $id): PolicyProfile
    {
        return PolicyProfile::query()->whereKey($id)->where('active', true)->first()
            ?? throw ValidationException::withMessages(['policy_profile_id' => 'Choose one of your policy profiles in use.']);
    }

    /** The first profile in use whose funding match appears in the requisition's funding references. */
    public static function matchFor(Requisition $requisition): ?PolicyProfile
    {
        $references = collect([$requisition->getAttribute('funding_reference')])
            ->merge($requisition->lines->map(fn ($line) => $line->getAttribute('funding_reference')))
            ->filter(fn ($r) => is_string($r) && trim($r) !== '')
            ->map(fn (string $r) => mb_strtolower($r));
        if ($references->isEmpty()) {
            return null;
        }

        return self::all(true)->first(fn (PolicyProfile $p) => $p->funding_match !== null
            && $references->contains(fn (string $r) => str_contains($r, mb_strtolower($p->funding_match))));
    }

    public static function of(SourcingEvent $event): ?PolicyProfile
    {
        return $event->policy_profile_id === null ? null : PolicyProfile::query()->find($event->policy_profile_id);
    }

    /**
     * The rules in force: the organization's, with the profile's changes.
     *
     * @return array{min_quotations: int, method_limits: array<string, mixed>, allow_self_approval: bool, late_policy: string, committee_methods: list<string>, conflict_declaration: bool, sealed_methods: list<string>, profile: string|null}
     */
    public static function effective(?PolicyProfile $profile): array
    {
        $settings = Workspace::settings();
        $changes = (array) ($profile->overrides ?? []);

        return [
            'min_quotations' => (int) ($changes['min_quotations'] ?? $settings->min_quotations),
            'method_limits' => array_replace((array) ($settings->method_limits ?? []), (array) ($changes['method_limits'] ?? [])),
            'allow_self_approval' => (bool) $settings->allow_self_approval,
            'late_policy' => (string) ($changes['late_policy'] ?? $settings->late_policy ?? 'record_late'),
            'committee_methods' => array_values((array) ($changes['committee_methods'] ?? $settings->committee_methods ?? [])),
            'conflict_declaration' => (bool) ($changes['require_conflict_declaration'] ?? $settings->require_conflict_declaration),
            'sealed_methods' => array_values(array_unique([...self::ALWAYS_SEALED, ...(array) ($changes['sealed_methods'] ?? $settings->sealed_methods ?? [])])),
            'profile' => $profile?->name,
        ];
    }

    public static function methodLimit(string $method, ?PolicyProfile $profile): ?int
    {
        $limit = self::effective($profile)['method_limits'][$method] ?? null;

        return is_numeric($limit) ? (int) $limit : null;
    }

    public static function sealedFor(string $method, ?PolicyProfile $profile): bool
    {
        return in_array($method, self::effective($profile)['sealed_methods'], true);
    }

    /**
     * @param  array<string, mixed>  $data  name, description, funding_match, active, and the override keys (absent or null: same as the organization)
     */
    public static function save(?PolicyProfile $profile, array $data, User $by): PolicyProfile
    {
        $name = trim((string) preg_replace('/\s+/', ' ', (string) ($data['name'] ?? '')));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name the profile, for example after the donor or fund.']);
        }
        if (PolicyProfile::query()->where('name_key', self::key($name))->when($profile, fn ($q) => $q->whereKeyNot($profile->id))->exists()) {
            throw ValidationException::withMessages(['name' => 'A profile already has this name.']);
        }

        $base = Workspace::settings()->currency;
        $overrides = [];
        if (isset($data['min_quotations']) && $data['min_quotations'] !== '') {
            $overrides['min_quotations'] = (int) $data['min_quotations'];
        }
        foreach ((array) ($data['method_limits'] ?? []) as $method => $value) {
            if (array_key_exists($method, Sourcing::LABELS) && $value !== null && trim((string) $value) !== '') {
                $overrides['method_limits'][$method] = Money::parse($value, $base, "method_limits.{$method}");
            }
        }
        if (isset($data['late_policy']) && $data['late_policy'] !== '') {
            $overrides['late_policy'] = (string) $data['late_policy'];
        }
        foreach (['committee_methods', 'sealed_methods'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $overrides[$key] = array_values(array_unique(array_map('strval', $data[$key])));
            }
        }
        if (isset($data['require_conflict_declaration']) && $data['require_conflict_declaration'] !== '') {
            $overrides['require_conflict_declaration'] = (bool) $data['require_conflict_declaration'];
        }
        $match = trim((string) ($data['funding_match'] ?? '')) ?: null;

        return DB::transaction(function () use ($profile, $data, $name, $overrides, $match, $by) {
            $model = $profile ?? new PolicyProfile;
            $model->fill([
                'name' => $name, 'name_key' => self::key($name), 'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'funding_match' => $match, 'overrides' => $overrides, 'active' => (bool) ($data['active'] ?? true),
            ]);
            $changed = array_keys($model->getDirty());
            $model->save();
            // Events already issued keep the rules copied then.
            AuditTrail::record($profile === null ? 'policy_profile.created' : 'policy_profile.updated', $model, $by, ['changed' => $changed, 'rules' => array_keys($overrides)]);

            return $model;
        });
    }
}
