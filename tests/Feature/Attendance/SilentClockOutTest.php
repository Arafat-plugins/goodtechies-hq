<?php

use App\Models\AttendanceRecord;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\AttendanceStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/*
|--------------------------------------------------------------------------
| A killed browser or a switched-off PC clocks out after the silence
|--------------------------------------------------------------------------
|
| No pagehide beacon arrives, so the closed-tab mark never exists. Every open tab (visible or in
| the background) moves `users.last_alive_at`; once it is older than
| `attendance_silence_minutes` (15 by default) the sweep clocks out AT it.
|
*/

beforeEach(function () {
    Carbon::setTestNow('2026-09-24 09:00:00');

    $this->seed();
    Cache::flush();

    $this->yaseen = User::where('email', 'yaseen@goodtechies.test')->firstOrFail();
    $this->tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();

    AttendanceRecord::query()
        ->whereIn('employee_id', [$this->yaseen->employee->id, $this->tapu->employee->id])
        ->whereDate('date', '2026-09-24')
        ->delete();

    app(AttendanceService::class)->clockIn($this->yaseen->employee, Carbon::parse('2026-09-24 09:00:00'));
});

function SILENT_record(object $test): AttendanceRecord
{
    return AttendanceRecord::query()
        ->where('employee_id', $test->yaseen->employee->id)
        ->whereDate('date', '2026-09-24')
        ->firstOrFail();
}

function SILENT_alive(User $user, string $at): void
{
    $user->forceFill(['last_alive_at' => Carbon::parse($at)])->saveQuietly();
}

it('clocks out at the last alive moment once the silence has passed', function () {
    SILENT_alive($this->yaseen, '2026-09-24 13:20:00');
    Carbon::setTestNow('2026-09-24 13:40:00');

    expect(app(AttendanceService::class)->clockOutSilent())->toContain($this->yaseen->employee->id)
        ->and(SILENT_record($this)->clock_out->format('H:i:s'))->toBe('13:20:00');
});

it('leaves somebody clocked in while the silence is shorter than the setting', function () {
    SILENT_alive($this->yaseen, '2026-09-24 13:30:00');
    Carbon::setTestNow('2026-09-24 13:40:00');

    expect(app(AttendanceService::class)->clockOutSilent())->not->toContain($this->yaseen->employee->id)
        ->and(SILENT_record($this)->clock_out)->toBeNull();
});

it('moves last_alive_at but not last_seen_at on a background beat, and both on a normal one', function () {
    $this->yaseen->forceFill(['last_alive_at' => null, 'last_seen_at' => null])->saveQuietly();

    Carbon::setTestNow('2026-09-24 10:00:00');
    $this->actingAs($this->yaseen)->post('/presence/heartbeat?background=1')->assertNoContent();

    $fresh = $this->yaseen->fresh();
    expect($fresh->last_alive_at?->format('H:i:s'))->toBe('10:00:00')
        ->and($fresh->last_seen_at)->toBeNull();

    Carbon::setTestNow('2026-09-24 10:01:00');
    $this->actingAs($this->yaseen)->post('/presence/heartbeat')->assertNoContent();

    $fresh = $this->yaseen->fresh();
    expect($fresh->last_alive_at?->format('H:i:s'))->toBe('10:01:00')
        ->and($fresh->last_seen_at?->format('H:i:s'))->toBe('10:01:00');
});

it('never clocks out before the clock-in', function () {
    SILENT_alive($this->yaseen, '2026-09-24 08:30:00');
    Carbon::setTestNow('2026-09-24 09:30:00');

    expect(app(AttendanceService::class)->clockOutSilent())->toContain($this->yaseen->employee->id)
        ->and(SILENT_record($this)->clock_out->format('H:i:s'))->toBe('09:00:00');
});

it('never touches somebody who does not clock (the remote timer)', function () {
    $record = AttendanceRecord::create([
        'employee_id' => $this->tapu->employee->id,
        'date' => '2026-09-24',
        'clock_in' => Carbon::parse('2026-09-24 09:00:00'),
        'status' => AttendanceStatus::Present,
    ]);
    SILENT_alive($this->tapu, '2026-09-24 09:05:00');
    Carbon::setTestNow('2026-09-24 13:40:00');

    expect(app(AttendanceService::class)->clockOutSilent())->not->toContain($this->tapu->employee->id)
        ->and($record->fresh()->clock_out)->toBeNull();
});

it('clocks out once when the sweep runs twice', function () {
    SILENT_alive($this->yaseen, '2026-09-24 13:20:00');
    Carbon::setTestNow('2026-09-24 13:40:00');

    expect(app(AttendanceService::class)->clockOutSilent())->toContain($this->yaseen->employee->id);

    Carbon::setTestNow('2026-09-24 13:41:00');
    expect(app(AttendanceService::class)->clockOutSilent())->not->toContain($this->yaseen->employee->id)
        ->and(SILENT_record($this)->clock_out->format('H:i:s'))->toBe('13:20:00')
        ->and(SILENT_record($this)->sessions()->count())->toBe(1);
});

it('clocks out a silent employee from the hq:timer-watchdog command', function () {
    SILENT_alive($this->yaseen, '2026-09-24 13:20:00');
    Carbon::setTestNow('2026-09-24 13:40:00');

    $this->artisan('hq:timer-watchdog')->assertSuccessful();

    expect(SILENT_record($this)->clock_out->format('H:i:s'))->toBe('13:20:00');
});

it('clocks out the next morning a day left open by a PC switched off in the evening', function () {
    SILENT_alive($this->yaseen, '2026-09-24 18:05:00');
    Carbon::setTestNow('2026-09-25 09:10:00');

    expect(app(AttendanceService::class)->clockOutSilent())->toContain($this->yaseen->employee->id)
        ->and(SILENT_record($this)->clock_out->format('Y-m-d H:i:s'))->toBe('2026-09-24 18:05:00');
});

it('leaves alone somebody the alive beat has never seen', function () {
    $this->yaseen->forceFill(['last_alive_at' => null, 'last_seen_at' => Carbon::parse('2026-09-24 09:01:00')])->saveQuietly();
    Carbon::setTestNow('2026-09-24 13:40:00');

    expect(app(AttendanceService::class)->clockOutSilent())->not->toContain($this->yaseen->employee->id)
        ->and(SILENT_record($this)->clock_out)->toBeNull();
});
