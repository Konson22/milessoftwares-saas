<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the audit trail. Values pass through clean(), which drops secrets
 * (passwords, tokens) whatever the caller hands in.
 */
final class Audit
{
    private const SECRET_KEYS = ['password', 'password_confirmation', 'current_password', 'remember_token', 'token', 'token_hash', 'secret'];

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public static function record(
        string $action,
        ?Model $entity = null,
        ?array $old = null,
        ?array $new = null,
        ?string $label = null,
        ?User $actor = null,
    ): AuditLog {
        $actor ??= Auth::user();
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return AuditLog::query()->create([
            'user_id' => $actor?->id,
            'user_name' => $actor?->name,
            'action' => $action,
            'entity_type' => $entity ? self::typeOf($entity) : null,
            'entity_id' => $entity?->getKey(),
            'entity_label' => $label ?? ($entity ? self::labelOf($entity) : null),
            'old_values' => $old === null ? null : self::clean($old),
            'new_values' => $new === null ? null : self::clean($new),
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 255) : null,
        ]);
    }

    /**
     * The attributes that changed on a model about to be saved: [old, new].
     *
     * @param  list<string>  $ignore
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function diff(Model $model, array $ignore = ['updated_at', 'created_at']): array
    {
        $old = [];
        $new = [];

        foreach ($model->getDirty() as $key => $value) {
            if (in_array($key, $ignore, true)) {
                continue;
            }

            $old[$key] = self::scalar($model->getOriginal($key));
            $new[$key] = self::scalar($model->getAttribute($key));
        }

        return [$old, $new];
    }

    public static function typeOf(Model $entity): string
    {
        return strtolower(class_basename($entity));
    }

    private static function labelOf(Model $entity): ?string
    {
        foreach (['reference', 'code', 'email', 'name', 'title', 'key'] as $attribute) {
            $value = $entity->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function clean(array $values): array
    {
        $clean = [];

        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), self::SECRET_KEYS, true)) {
                continue;
            }

            $clean[$key] = is_array($value) ? self::clean($value) : self::scalar($value);
        }

        return $clean;
    }

    private static function scalar(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
            default => $value,
        };
    }
}
