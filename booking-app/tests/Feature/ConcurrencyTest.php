<?php

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Two real PostgreSQL sessions racing for the same resource and time. These
 * run outside the per-test transaction, so they create and remove their own
 * committed rows.
 */

beforeEach(function () {
    foreach (['race_a', 'race_b'] as $name) {
        config(["database.connections.{$name}" => config('database.connections.pgsql')]);
    }
    /** @var Connection $a */
    $a = DB::connection('race_a');
    $this->a = $a;
    $this->b = DB::connection('race_b');
    $this->b->statement("SET lock_timeout = '1500ms'");

    $organizationId = (string) Str::uuid();
    $userId = (string) Str::uuid();
    $a->table('users')->insert(['id' => $userId, 'name' => 'Racer', 'email' => uniqid('racer').'@example.test', 'created_at' => now(), 'updated_at' => now()]);
    $typeId = $a->table('resource_types')->insertGetId(['organization_id' => $organizationId, 'name' => 'Race rooms', 'code' => 'race', 'kind' => 'space', 'created_at' => now(), 'updated_at' => now()]);
    $resourceId = $a->table('resources')->insertGetId(['organization_id' => $organizationId, 'resource_type_id' => $typeId, 'name' => 'Race Room '.uniqid(), 'code' => strtoupper(substr(uniqid('R'), -8)), 'capacity_mode' => 'exclusive', 'seats' => 10, 'hours_mode' => 'always', 'status' => 'active', 'approval_policy' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    $this->ids = compact('organizationId', 'userId', 'typeId', 'resourceId');

    // An approved booking of the resource: the booking row, then its line
    // (the line holds because its booking is approved).
    $this->book = function (Connection $c, string $ref, string $start, string $end) use ($organizationId, $userId, $resourceId): void {
        $id = $c->table('bookings')->insertGetId([
            'organization_id' => $organizationId, 'reference' => $ref, 'organizer_id' => $userId, 'created_by' => $userId, 'title' => $ref,
            'starts_at' => $start, 'ends_at' => $end, 'participants' => 2, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $c->table('booking_lines')->insert([
            'organization_id' => $organizationId, 'booking_id' => $id, 'resource_id' => $resourceId, 'quantity' => 1, 'exclusive' => true,
            'starts_at' => $start, 'ends_at' => $end, 'blocked_until' => $end, 'created_at' => now(), 'updated_at' => now(),
        ]);
    };
    $this->held = fn () => $this->a->table('bookings')
        ->whereIn('id', $this->a->table('booking_lines')->where('resource_id', $resourceId)->where('holds', true)->select('booking_id'))
        ->orderBy('reference')->pluck('reference')->all();
});

afterEach(function () {
    foreach ([$this->b, $this->a] as $c) {
        while ($c->transactionLevel() > 0) {
            $c->rollBack();
        }
    }
    $bookings = $this->a->table('booking_lines')->where('resource_id', $this->ids['resourceId'])->pluck('booking_id');
    $this->a->table('booking_lines')->where('resource_id', $this->ids['resourceId'])->delete();
    $this->a->table('bookings')->whereIn('id', $bookings)->delete();
    $this->a->table('bookings')->where('organization_id', $this->ids['organizationId'])->delete();
    $this->a->table('resources')->where('id', $this->ids['resourceId'])->delete();
    $this->a->table('resource_types')->where('id', $this->ids['typeId'])->delete();
    $this->a->table('users')->where('id', $this->ids['userId'])->delete();
    DB::purge('race_a');
    DB::purge('race_b');
});

it('lets only one of two simultaneous overlapping approvals commit', function () {
    $this->a->beginTransaction();
    ($this->book)($this->a, 'RACE-A', '2030-01-07 09:00:00+00', '2030-01-07 10:00:00+00');

    // B tries the overlapping slot while A has not committed: PostgreSQL makes
    // B wait for A (it does not let both through). It gives up after the lock
    // timeout here.
    $this->b->beginTransaction();
    $waited = false;
    try {
        ($this->book)($this->b, 'RACE-B', '2030-01-07 09:30:00+00', '2030-01-07 10:30:00+00');
    } catch (QueryException $e) {
        $waited = $e->getCode() === '55P03'; // lock_not_available
    }
    $this->b->rollBack();
    expect($waited)->toBeTrue();

    $this->a->commit();

    // Once A has committed, B's attempt is refused by the exclusion constraint.
    $code = null;
    $this->b->beginTransaction();
    try {
        ($this->book)($this->b, 'RACE-B', '2030-01-07 09:30:00+00', '2030-01-07 10:30:00+00');
    } catch (QueryException $e) {
        $code = $e->getCode();
    }
    $this->b->rollBack();

    expect($code)->toBe('23P01')->and(($this->held)())->toBe(['RACE-A']);
});

it('lets a rival commit when the first transaction rolls back', function () {
    $this->a->beginTransaction();
    ($this->book)($this->a, 'RACE-A', '2030-01-08 09:00:00+00', '2030-01-08 10:00:00+00');
    $this->a->rollBack();

    ($this->book)($this->b, 'RACE-B', '2030-01-08 09:30:00+00', '2030-01-08 10:30:00+00');

    expect(($this->held)())->toBe(['RACE-B']);
});

it('serializes writers on the resource row lock', function () {
    $this->a->beginTransaction();
    $this->a->select('select id from resources where id = ? for update', [$this->ids['resourceId']]);

    $this->b->beginTransaction();
    $blocked = false;
    try {
        $this->b->select('select id from resources where id = ? for update', [$this->ids['resourceId']]);
    } catch (QueryException $e) {
        $blocked = $e->getCode() === '55P03';
    }
    $this->b->rollBack();
    $this->a->rollBack();

    expect($blocked)->toBeTrue();
});
