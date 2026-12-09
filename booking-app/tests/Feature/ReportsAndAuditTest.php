<?php

use App\Enums\ApprovalPolicy;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Resource;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    $this->room = Resource::factory()->create(['approval_policy' => ApprovalPolicy::Automatic]);
    $this->alice = $this->userWithRole('staff');
    $this->bob = $this->userWithRole('staff');
    $this->actingAs($this->alice)->post('/bookings', bookingPayload($this->room, ['start_time' => '09:00', 'end_time' => '10:00']));
    $this->actingAs($this->alice)->post('/bookings', bookingPayload($this->room, ['start_time' => '11:00', 'end_time' => '12:30']));
    $this->actingAs($this->bob)->post('/bookings', bookingPayload($this->room, ['start_time' => '14:00', 'end_time' => '15:00']));
    $this->range = ['from' => futureDate(), 'to' => futureDate()];
});

it('counts bookings and reserved hours accurately', function () {
    $this->actingAs($this->userWithRole('administrator'))
        ->get('/reports?'.http_build_query(['type' => 'summary'] + $this->range))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('report.totals.total', 3)
            ->where('report.totals.approved', 3)
            ->where('report.totals.hours', 3.5));
});

it('limits staff reports to their own bookings', function () {
    $this->actingAs($this->bob)
        ->get('/reports?'.http_build_query(['type' => 'summary'] + $this->range))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('scope', 'own')->where('report.totals.total', 1));
});

it('exports PDF and Excel and records the export', function () {
    $this->actingAs($this->userWithRole('administrator'));

    $pdf = $this->get('/reports/export?'.http_build_query(['type' => 'summary', 'format' => 'pdf'] + $this->range))->assertOk();
    expect($pdf->headers->get('content-type'))->toContain('pdf');

    $xlsx = $this->get('/reports/export?'.http_build_query(['type' => 'history', 'format' => 'xlsx'] + $this->range))->assertOk();
    expect($xlsx->headers->get('content-type'))->toContain('spreadsheet');

    expect(AuditLog::query()->where('action', 'report.exported')->count())->toBe(2);
});

it('keeps other people\'s bookings out of a staff export', function () {
    $response = $this->actingAs($this->bob)->get('/reports/export?'.http_build_query(['type' => 'history', 'format' => 'xlsx', 'user' => $this->alice->id] + $this->range))->assertOk();

    $path = tempnam(sys_get_temp_dir(), 'rpt').'.xlsx';
    file_put_contents($path, $response->streamedContent() ?: $response->getContent());
    $reader = new Reader;
    $reader->open($path);
    $text = '';
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $text .= implode('|', array_map(fn ($c) => (string) $c->getValue(), $row->getCells()))."\n";
        }
    }
    $reader->close();
    @unlink($path);

    $aliceRefs = Booking::query()->where('organizer_id', $this->alice->id)->pluck('reference');
    foreach ($aliceRefs as $ref) {
        expect($text)->not->toContain($ref);
    }
    expect($text)->toContain(Booking::query()->where('organizer_id', $this->bob->id)->value('reference'));
});

it('refuses the audit trail to staff', function () {
    $this->actingAs($this->alice)->get('/audit')->assertForbidden();
});

it('keeps the audit trail append-only', function () {
    expect(fn () => DB::table('audit_logs')->update(['action' => 'tampered']))->toThrow(QueryException::class);
});

it('never writes passwords into the audit trail', function () {
    $admin = $this->userWithRole('administrator');
    $this->actingAs($admin)->post('/users', [
        'name' => 'New Person', 'email' => 'new.person@example.test', 'role_id' => $this->alice->role_id,
        'send_invitation' => false, 'password' => 'Sup3rSecret!x', 'password_confirmation' => 'Sup3rSecret!x',
    ])->assertSessionHasNoErrors();

    $all = AuditLog::query()->get()->map(fn ($l) => json_encode([$l->old_values, $l->new_values]))->implode(' ');
    expect($all)->not->toContain('Sup3rSecret');
});

it('keeps each report\'s own notes', function () {
    $this->actingAs($this->userWithRole('administrator'))
        ->get('/reports?'.http_build_query(['type' => 'operations'] + $this->range))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('report.notes', 2)->where('report.notes.1', fn ($note) => str_contains($note, 'several resources')));
});
