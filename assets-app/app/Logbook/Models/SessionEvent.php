<?php

namespace App\Logbook\Models;

use App\Logbook\Models\Concerns\TenantModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something that happened during a session entry (ADR-0037 A10): a pause,
 * a resume, an intermediate reading, a note, or a handover to another
 * member. Never changed, except a handover's answer.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $log_entry_id
 * @property string|null $client_id
 * @property string $type pause|resume|reading|note|handover
 * @property CarbonImmutable $at
 * @property string $recorded_by
 * @property string|null $note
 * @property string|null $field
 * @property string|null $value
 * @property string|null $to_user_id
 * @property string|null $answer accepted|declined|cancelled; null while a handover waits
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable|null $created_at
 * @property-read Entry $entry
 * @property-read User $recorder
 * @property-read User|null $receiver
 */
class SessionEvent extends Model
{
    use TenantModel;

    public const UPDATED_AT = null;

    protected $table = 'log_session_events';

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return [
            'at' => 'immutable_datetime',
            'answered_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'log_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
