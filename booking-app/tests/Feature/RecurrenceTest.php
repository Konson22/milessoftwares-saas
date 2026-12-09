<?php

use App\Enums\ApprovalPolicy;
use App\Models\Booking;
use App\Models\BookingSeries;
use App\Models\Resource;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);
    $this->staff = $this->userWithRole('staff');
    $this->actingAs($this->staff);
    $this->start = futureDate();
    $this->weekday = CarbonImmutable::parse($this->start)->isoWeekday();
});

it('creates every occurrence of a weekly series', function () {
    $this->post('/bookings', bookingPayload($this->room, weekly($this->start, $this->weekday, 4)))->assertSessionHasNoErrors();

    $series = BookingSeries::query()->sole();
    expect($series->reference)->toMatch('/^SR-\d{4}-\d{4}$/')
        ->and(Booking::query()->where('series_id', $series->id)->count())->toBe(4);
});

it('refuses the whole series when one occurrence conflicts, never skipping it silently', function () {
    $third = CarbonImmutable::parse($this->start)->addWeeks(2)->toDateString();
    $this->post('/bookings', bookingPayload($this->room, ['start_date' => $third]));

    $this->post('/bookings', bookingPayload($this->room, weekly($this->start, $this->weekday, 4)))
        ->assertSessionHasErrors('booking')
        ->assertSessionHas('conflict', fn ($c) => collect($c['occurrences'])->pluck('date')->contains($third));

    expect(BookingSeries::query()->count())->toBe(0)->and(Booking::query()->count())->toBe(1);
});

it('books the series when the conflicting date is excluded explicitly', function () {
    $third = CarbonImmutable::parse($this->start)->addWeeks(2)->toDateString();
    $this->post('/bookings', bookingPayload($this->room, ['start_date' => $third]));

    $this->post('/bookings', bookingPayload($this->room, weekly($this->start, $this->weekday, 4, [$third])))->assertSessionHasNoErrors();

    expect(Booking::query()->whereNotNull('series_id')->count())->toBe(3);
});

it('previews occurrences with their problems in the live check', function () {
    $this->postJson('/bookings/check', bookingPayload($this->room, weekly($this->start, $this->weekday, 3)))
        ->assertOk()->assertJsonPath('ok', true)->assertJsonCount(3, 'occurrences');
});

it('cancels this and future occurrences only', function () {
    $this->post('/bookings', bookingPayload($this->room, weekly($this->start, $this->weekday, 4)));
    $occurrences = Booking::query()->orderBy('starts_at')->get();

    $this->post("/bookings/{$occurrences[2]->id}/cancel", ['reason' => 'Programme ended', 'scope' => 'future'])->assertSessionHasNoErrors();

    expect(Booking::query()->orderBy('starts_at')->pluck('status')->map->value->all())
        ->toBe(['approved', 'approved', 'cancelled', 'cancelled']);
});

it('caps the number of occurrences', function () {
    $this->post('/bookings', bookingPayload($this->room, weekly($this->start, $this->weekday, 1000)))->assertSessionHasErrors('recurrence.count');
});
