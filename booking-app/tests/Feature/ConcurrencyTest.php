<?php

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Two real PostgreSQL sessions racing for the same hall and time. These run
 * outside the per-test transaction, so they create and remove their own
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
    $hallId = $a->table('halls')->insertGetId(['organization_id' => $organizationId, 'name' => 'Race Hall '.uniqid(), 'code' => strtoupper(substr(uniqid('R'), -8)), 'capacity' => 10, 'status' => 'active', 'approval_policy' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    $this->ids = compact('organizationId', 'userId', 'hallId');
    $this->row = fn (string $ref, string $start, string $end) => [
        'organization_id' => $organizationId, 'reference' => $ref, 'hall_id' => $hallId, 'organizer_id' => $userId, 'created_by' => $userId, 'title' => $ref,
        'starts_at' => $start, 'ends_at' => $end, 'blocked_until' => $end, 'participants' => 2, 'status' => 'approved',
        'created_at' => now(), 'updated_at' => now(),
    ];
});

afterEach(function () {
    foreach ([$this->b, $this->a] as $c) {
        while ($c->transactionLevel() > 0) {
            $c->rollBack();
        }
    }
    $this->a->table('bookings')->where('hall_id', $this->ids['hallId'])->delete();
    $this->a->table('halls')->where('id', $this->ids['hallId'])->delete();
    $this->a->table('users')->where('id', $this->ids['userId'])->delete();
    DB::purge('race_a');
    DB::purge('race_b');
});

it('lets only one of two simultaneous overlapping approvals commit', function () {
    $this->a->beginTransaction();
    $this->a->table('bookings')->insert(($this->row)('RACE-A', '2030-01-07 09:00:00+00', '2030-01-07 10:00:00+00'));

    // B tries the overlapping slot while A has not committed: PostgreSQL makes
    // B wait for A (it does not let both through). It gives up after the lock
    // timeout here.
    $this->b->beginTransaction();
    $waited = false;
    try {
        $this->b->table('bookings')->insert(($this->row)('RACE-B', '2030-01-07 09:30:00+00', '2030-01-07 10:30:00+00'));
    } catch (QueryException $e) {
        $waited = $e->getCode() === '55P03'; // lock_not_available
    }
    $this->b->rollBack();
    expect($waited)->toBeTrue();

    $this->a->commit();

    // Once A has committed, B's attempt is refused by the exclusion constraint.
    $code = null;
    try {
        $this->b->table('bookings')->insert(($this->row)('RACE-B', '2030-01-07 09:30:00+00', '2030-01-07 10:30:00+00'));
    } catch (QueryException $e) {
        $code = $e->getCode();
    }

    expect($code)->toBe('23P01')
        ->and($this->a->table('bookings')->where('hall_id', $this->ids['hallId'])->count())->toBe(1);
});

it('lets a rival commit when the first transaction rolls back', function () {
    $this->a->beginTransaction();
    $this->a->table('bookings')->insert(($this->row)('RACE-A', '2030-01-08 09:00:00+00', '2030-01-08 10:00:00+00'));
    $this->a->rollBack();

    $this->b->table('bookings')->insert(($this->row)('RACE-B', '2030-01-08 09:30:00+00', '2030-01-08 10:30:00+00'));

    expect($this->a->table('bookings')->where('hall_id', $this->ids['hallId'])->pluck('reference')->all())->toBe(['RACE-B']);
});

it('serializes writers on the hall row lock', function () {
    $this->a->beginTransaction();
    $this->a->select('select id from halls where id = ? for update', [$this->ids['hallId']]);

    $this->b->beginTransaction();
    $blocked = false;
    try {
        $this->b->select('select id from halls where id = ? for update', [$this->ids['hallId']]);
    } catch (QueryException $e) {
        $blocked = $e->getCode() === '55P03';
    }
    $this->b->rollBack();
    $this->a->rollBack();

    expect($blocked)->toBeTrue();
});
