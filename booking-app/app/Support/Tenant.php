<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The current workspace, for the few places Eloquent's tenant scope does not
 * reach: validation rules and query-builder statements.
 */
final class Tenant
{
    public static function id(): string
    {
        return app(CurrentTenant::class)->require()->id;
    }

    /** A record of this workspace's table. */
    public static function exists(string $table, string $column = 'id'): Exists
    {
        return Rule::exists($table, $column)->where('organization_id', self::id());
    }

    /** Unique within this workspace's rows of the table. */
    public static function unique(string $table, string $column): Unique
    {
        return Rule::unique($table, $column)->where('organization_id', self::id());
    }
}
