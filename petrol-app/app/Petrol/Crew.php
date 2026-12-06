<?php

namespace App\Petrol;

use App\Models\Attendant;
use App\Models\Station;
use Illuminate\Contracts\Auth\Authenticatable;
use Miles\PlatformClient\Access\CurrentAccess;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * A pump attendant and nothing more at a branch: not an owner, cannot
 * open, close or approve shifts, cannot count cash, and is linked to an
 * active attendant record. They see their own bills and cash only.
 */
class Crew
{
    /** @var array<string, array{attendantId: string, name: string, billsOnly: bool}|null> */
    private array $cache = [];

    /**
     * @return array{attendantId: string, name: string, billsOnly: bool}|null
     */
    public function at(?string $branchId, ?Authenticatable $user): ?array
    {
        if ($branchId === null || $user === null || ! app(CurrentTenant::class)->has()) {
            return null;
        }
        $key = $branchId.'|'.$user->getAuthIdentifier();
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        return $this->cache[$key] = $this->resolve($branchId, (string) $user->getAuthIdentifier());
    }

    /**
     * @return array{attendantId: string, name: string, billsOnly: bool}|null
     */
    private function resolve(string $branchId, string $userId): ?array
    {
        $access = app(CurrentAccess::class)->get();
        if ($access === null || $access->isOwner) {
            return null;
        }
        foreach ([Permissions::SHIFTS_OPEN, Permissions::SHIFTS_CLOSE, Permissions::CASH_CONFIRM, Permissions::SHIFTS_APPROVE] as $office) {
            if ($access->allowsIn($office, branchId: $branchId)) {
                return null;
            }
        }
        $attendant = Attendant::query()->where('user_id', $userId)->where('active', true)->first(['id', 'name']);
        if ($attendant === null) {
            return null;
        }

        return [
            'attendantId' => $attendant->id,
            'name' => $attendant->name,
            'billsOnly' => Station::billsOnlyAt($branchId),
        ];
    }
}
