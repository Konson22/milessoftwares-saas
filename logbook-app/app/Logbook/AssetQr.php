<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * QR labels (ADR-0034 decision 8). A label carries a random token and the
 * scan address only: no name, serial or person. Scanning opens the asset
 * after sign-in, inside the workspace, through the usual permissions; a
 * token from another workspace finds nothing. Replacing a label (lost or
 * copied) gives a new token and the old one stops working.
 */
final class AssetQr
{
    public static function token(LogResource $resource): string
    {
        if ($resource->qr_token === null) {
            $resource->forceFill(['qr_token' => self::fresh()])->save();
        }

        return (string) $resource->qr_token;
    }

    public static function replace(LogResource $resource, User $by): string
    {
        $resource->forceFill(['qr_token' => self::fresh()])->save();
        AuditTrail::record('resource.label_replaced', $resource, $by);

        return (string) $resource->qr_token;
    }

    public static function find(string $token): ?LogResource
    {
        return preg_match('/^[A-Za-z0-9]{24,40}$/', $token) === 1
            ? LogResource::query()->where('qr_token', $token)->first()
            : null;
    }

    private static function fresh(): string
    {
        return Str::random(32);
    }
}
