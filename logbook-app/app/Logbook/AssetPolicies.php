<?php

namespace App\Logbook;

use App\Logbook\Models\AssetPolicy;
use App\Logbook\Models\AssetPolicyVersion;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyAcknowledgement;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acceptable-use and asset policies (ADR-0039 phase A3, brief §19).
 *
 * - Managers (asset_policies.manage) write a draft, then publish it: the
 *   published version is fixed and the previous one becomes superseded.
 * - People in the audience acknowledge the version in force, in the app;
 *   an officer may record a signed paper form for someone, saying so.
 * - Acknowledgements point at a version: a new version needs a new
 *   acknowledgement, and the earlier ones stay as history.
 * - The audience is everyone, or the members and people of some
 *   departments (by their personnel profile).
 */
final class AssetPolicies
{
    public const MANAGE = 'logbook.asset_policies.manage';

    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::MANAGE) || $member->can('logbook.manage');
    }

    /** Readers of the acknowledgement status of everyone. */
    public static function oversees(?Member $member = null): bool
    {
        $member ??= Member::current();

        return self::manages($member) || $member->can('logbook.reports.view') || $member->can('logbook.audit.view');
    }

    /**
     * @param  array<string, mixed>  $data  title, topic, audience, department_ids, content, effective_from
     */
    public static function create(array $data, User $by): AssetPolicy
    {
        abort_unless(self::manages(), 403, 'Only policy managers write policies.');
        $fields = self::policyFields($data);
        $content = self::content($data['content'] ?? null);

        return DB::transaction(function () use ($fields, $content, $data, $by) {
            $policy = AssetPolicy::query()->create([...$fields, 'created_by' => $by->id]);
            AssetPolicyVersion::query()->create([
                'policy_id' => $policy->id, 'version' => 1, 'content' => $content,
                'effective_from' => self::day($data['effective_from'] ?? null) ?? Assignments::today(),
                'status' => 'draft', 'created_by' => $by->id,
            ]);
            AuditTrail::record('asset_policy.created', $policy, $by, ['title' => $policy->title]);

            return $policy;
        });
    }

    /** @param  array<string, mixed>  $data */
    public static function update(AssetPolicy $policy, array $data, User $by): AssetPolicy
    {
        abort_unless(self::manages(), 403, 'Only policy managers write policies.');
        $fields = self::policyFields($data);
        $before = ['title' => $policy->title, 'audience' => $policy->audience, 'department_ids' => $policy->department_ids];
        $policy->forceFill($fields)->save();
        AuditTrail::record('asset_policy.updated', $policy, $by, ['before' => $before, 'after' => array_intersect_key($fields, $before)]);

        return $policy;
    }

    /**
     * Writes the draft: a new one (copying the version in force) or the open one.
     *
     * @param  array<string, mixed>  $data  content, change_note, effective_from
     */
    public static function saveDraft(AssetPolicy $policy, array $data, User $by): AssetPolicyVersion
    {
        abort_unless(self::manages(), 403, 'Only policy managers write policies.');
        $content = self::content($data['content'] ?? null);

        return DB::transaction(function () use ($policy, $data, $content, $by) {
            AssetPolicy::query()->whereKey($policy->id)->lockForUpdate()->first();
            $draft = AssetPolicyVersion::query()->where('policy_id', $policy->id)->where('status', 'draft')->first();
            $fields = [
                'content' => $content,
                'change_note' => is_string($data['change_note'] ?? null) && trim($data['change_note']) !== '' ? mb_substr(trim($data['change_note']), 0, 500) : null,
                'effective_from' => self::day($data['effective_from'] ?? null) ?? Assignments::today(),
            ];
            if ($draft !== null) {
                $draft->forceFill($fields)->save();

                return $draft;
            }
            $next = (int) AssetPolicyVersion::query()->where('policy_id', $policy->id)->max('version') + 1;

            return AssetPolicyVersion::query()->create([...$fields, 'policy_id' => $policy->id, 'version' => $next, 'status' => 'draft', 'created_by' => $by->id]);
        });
    }

    /** Publishes the draft; the version in force before it is superseded, its acknowledgements kept. */
    public static function publish(AssetPolicy $policy, User $by): AssetPolicyVersion
    {
        abort_unless(self::manages(), 403, 'Only policy managers publish policies.');

        return DB::transaction(function () use ($policy, $by) {
            AssetPolicy::query()->whereKey($policy->id)->lockForUpdate()->first();
            $draft = AssetPolicyVersion::query()->where('policy_id', $policy->id)->where('status', 'draft')->first()
                ?? throw ValidationException::withMessages(['policy' => 'There is no draft to publish.']);
            if ($policy->archived_at !== null) {
                throw ValidationException::withMessages(['policy' => 'This policy is archived.']);
            }
            $previous = AssetPolicyVersion::query()->where('policy_id', $policy->id)->where('status', 'published')->first();
            $previous?->forceFill(['status' => 'superseded'])->save();
            $draft->forceFill(['status' => 'published', 'published_by' => $by->id, 'published_at' => now()])->save();
            AuditTrail::record('asset_policy.published', $policy, $by, [
                'version' => $draft->version, 'previous' => $previous?->version, 'effective_from' => $draft->effective_from->toDateString(),
            ]);
            Notifications::later(self::class, 'notifyPublished', [$draft->id, $by->id]);

            return $draft;
        });
    }

    public static function archive(AssetPolicy $policy, User $by): AssetPolicy
    {
        abort_unless(self::manages(), 403, 'Only policy managers archive policies.');
        $policy->forceFill(['archived_at' => now()])->save();
        AuditTrail::record('asset_policy.archived', $policy, $by, ['title' => $policy->title]);

        return $policy;
    }

    public static function current(AssetPolicy $policy): ?AssetPolicyVersion
    {
        return AssetPolicyVersion::query()->where('policy_id', $policy->id)->where('status', 'published')->first();
    }

    /** The signed-in member acknowledges the version in force. */
    public static function acknowledge(AssetPolicy $policy, User $by): PolicyAcknowledgement
    {
        $version = self::current($policy) ?? throw ValidationException::withMessages(['policy' => 'This policy has no published version.']);
        if (! self::applies($policy, 'user', $by->id)) {
            throw ValidationException::withMessages(['policy' => 'This policy is not addressed to you.']);
        }

        return self::store($policy, $version, 'user', $by->id, 'in_app', null, $by);
    }

    /**
     * An officer records that someone signed the paper form of the version in force.
     *
     * @param  array<string, mixed>  $data  holder_type, holder_id, acknowledged_on, note
     */
    public static function recordPaper(AssetPolicy $policy, array $data, User $by): PolicyAcknowledgement
    {
        abort_unless(self::manages(), 403, 'Only policy managers record signed forms.');
        $version = self::current($policy) ?? throw ValidationException::withMessages(['policy' => 'This policy has no published version.']);
        $type = is_string($data['holder_type'] ?? null) ? $data['holder_type'] : '';
        $id = is_string($data['holder_id'] ?? null) ? $data['holder_id'] : '';
        $valid = match ($type) {
            'user' => WorkspaceMember::query()->ofUser($id)->exists(),
            'person' => Person::query()->whereKey($id)->whereNull('user_id')->exists(),
            default => false,
        };
        if (! $valid) {
            throw ValidationException::withMessages(['holder_id' => 'Choose the member or person who signed.']);
        }
        if (! self::applies($policy, $type, $id)) {
            throw ValidationException::withMessages(['holder_id' => 'This policy is not addressed to them.']);
        }
        $note = is_string($data['note'] ?? null) && trim($data['note']) !== '' ? mb_substr(trim($data['note']), 0, 500) : null;
        if ($note === null) {
            throw ValidationException::withMessages(['note' => 'Say where the signed form is kept (file reference).']);
        }
        $on = self::day($data['acknowledged_on'] ?? null);
        if ($on !== null && $on > Assignments::today()) {
            throw ValidationException::withMessages(['acknowledged_on' => 'It cannot be signed in the future.']);
        }

        return self::store($policy, $version, $type, $id, 'paper', $note, $by, $on);
    }

    /** Whether the policy is addressed to this holder. */
    public static function applies(AssetPolicy $policy, string $type, string $id): bool
    {
        if ($policy->audience !== 'departments') {
            return true;
        }
        $department = AllocationPolicy::profile($type, $id)?->department_id;

        return $department !== null && in_array($department, $policy->department_ids ?? [], true);
    }

    /**
     * The audience of the policy and whether each one acknowledged the version in force.
     *
     * @return list<array{type: string, id: string, name: string, acknowledged: bool, at: string|null, method: string|null}>
     */
    public static function status(AssetPolicy $policy): array
    {
        $version = self::current($policy);
        $acks = $version !== null ? PolicyAcknowledgement::query()->where('policy_version_id', $version->id)->get()
            ->keyBy(fn (PolicyAcknowledgement $a) => "{$a->holder_type}:{$a->holder_id}") : collect();
        $rows = [];
        $members = User::query()->whereIn('id', WorkspaceMember::query()->select('user_id'))->orderBy('name')->get(['id', 'name']);
        foreach ($members as $user) {
            if (in_array(AllocationPolicy::profile('user', $user->id)?->employment_status, Person::INACTIVE, true)) {
                continue;
            }
            $rows[] = ['type' => 'user', 'id' => $user->id, 'name' => $user->name];
        }
        foreach (Person::query()->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')->get(['id', 'name']) as $person) {
            $rows[] = ['type' => 'person', 'id' => $person->id, 'name' => $person->name];
        }
        $out = [];
        foreach ($rows as $row) {
            if (! self::applies($policy, $row['type'], $row['id'])) {
                continue;
            }
            $ack = $acks->get("{$row['type']}:{$row['id']}");
            $out[] = [...$row, 'acknowledged' => $ack !== null, 'at' => $ack?->acknowledged_at->toIso8601String(), 'method' => $ack?->method];
        }

        return $out;
    }

    public static function notifyPublished(string $versionId, ?string $actorId): void
    {
        $version = AssetPolicyVersion::query()->with('policy')->find($versionId);
        if ($version === null || $version->status !== 'published') {
            return;
        }
        foreach (WorkspaceMember::query()->pluck('user_id') as $userId) {
            if (! self::applies($version->policy, 'user', (string) $userId)) {
                continue;
            }
            Notifications::tell((string) $userId, [
                'category' => 'asset', 'event' => 'policy.published',
                'title' => "Please read and acknowledge: {$version->policy->title} (version {$version->version})",
                'subject_type' => 'asset_policy', 'subject_id' => $version->policy_id, 'link' => "asset-policies/{$version->policy_id}",
                'dedupe' => "asset_policy:{$version->id}:published", 'email' => true,
            ], null, $actorId);
        }
    }

    private static function store(AssetPolicy $policy, AssetPolicyVersion $version, string $type, string $id, string $method, ?string $note, User $by, ?string $on = null): PolicyAcknowledgement
    {
        try {
            return DB::transaction(function () use ($policy, $version, $type, $id, $method, $note, $by, $on) {
                $ack = PolicyAcknowledgement::query()->create([
                    'policy_id' => $policy->id, 'policy_version_id' => $version->id, 'holder_type' => $type, 'holder_id' => $id,
                    'acknowledged_at' => $on !== null ? CarbonImmutable::parse($on.' 12:00', Assignments::timezone()) : now(),
                    'method' => $method, 'recorded_by' => $by->id, 'note' => $note,
                ]);
                AuditTrail::record('asset_policy.acknowledged', $policy, $by, [
                    'version' => $version->version, 'holder' => AllocationPolicy::holderName($type, $id), 'method' => $method, 'note' => $note,
                ]);

                return $ack;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['policy' => 'This version is already acknowledged.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function policyFields(array $data): array
    {
        $errors = [];
        $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
        if ($title === '') {
            $errors['title'] = 'Give the policy a title.';
        }
        $topic = is_string($data['topic'] ?? null) && array_key_exists($data['topic'], AssetPolicy::TOPICS) ? $data['topic'] : 'other';
        $audience = ($data['audience'] ?? 'everyone') === 'departments' ? 'departments' : 'everyone';
        $departments = null;
        if ($audience === 'departments') {
            $known = Departments::names();
            $departments = array_values(array_filter(is_array($data['department_ids'] ?? null) ? $data['department_ids'] : [],
                fn ($id) => is_string($id) && array_key_exists($id, $known)));
            if ($departments === []) {
                $errors['department_ids'] = 'Choose at least one department.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['title' => mb_substr($title, 0, 200), 'topic' => $topic, 'audience' => $audience, 'department_ids' => $departments];
    }

    private static function content(mixed $value): string
    {
        $content = is_string($value) ? trim($value) : '';
        if (mb_strlen($content) < 20) {
            throw ValidationException::withMessages(['content' => 'Write the policy text (at least a sentence or two).']);
        }

        return mb_substr($content, 0, 60000);
    }

    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value)?->toDateString();
    }
}
