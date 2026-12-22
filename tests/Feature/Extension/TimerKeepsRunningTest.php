<?php

use App\Models\ActivitySample;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Services\ExtensionPairingService;
use App\Services\TimerService;
use App\Support\RoleName;
use App\Support\TimerFlag;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| The remote timer keeps running (December 2026 issue list, phase 2)
|--------------------------------------------------------------------------
|
| *"remote user er extension timer naki majhe majhe off hoye jay"*. Three
| causes, three rules:
|
| 1. Closing the last goodERP TAB no longer stops the timer while the
|    extension is still checking in (it beats once a minute; the tab rule
|    waited 30 s, so it lost about half the time).
| 2. A stop the SERVER made for silence or a closed tab is undone when the
|    extension reconnects with minutes that prove it kept recording — a power
|    cut or a dropped connection no longer stops the timer and loses the
|    minutes. A stop the person made, a sleep (a hole in the minutes) or a
|    newer session keeps the stop.
| 3. A running entry whose next batch begins after a silence longer than the
|    timeout ends at its last check-in instead of counting the silence.
|
| And the state says how the last session ended (`last_stop`), so the
| extension can tell the person why.
|
*/

const KEEP_NOW = '2026-09-24 09:00:00';

beforeEach(function (): void {
    Carbon::setTestNow(KEEP_NOW);

    $this->seed(RolePermissionSeeder::class);
    $this->seed(SettingsSeeder::class);

    $this->tapu = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();
    $project = Project::factory()->create(['name' => 'Keep running project']);
    $this->task = Task::factory()->create(['project_id' => $project->id, 'title' => 'Keep running task']);
    $this->task->assignees()->attach($this->tapu->id, ['is_primary' => true]);

    $this->timer = app(TimerService::class);

    $pairing = app(ExtensionPairingService::class);
    $this->token = $pairing->exchange($pairing->mintCode($this->tapu->user), 'Chrome on KEEP', (string) Str::uuid())['token'];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** One active sample per minute, from `$from` to `$to` inclusive (H:i on the test day). */
function KEEP_minutes(string $from, string $to): array
{
    $samples = [];
    $at = Carbon::parse("2026-09-24 {$from}:00");
    $end = Carbon::parse("2026-09-24 {$to}:00");

    while ($at->lessThanOrEqualTo($end)) {
        $samples[] = ['minute' => $at->toIso8601String(), 'state' => 'active', 'call_source' => null, 'sites' => []];
        $at = $at->copy()->addMinute();
    }

    return $samples;
}

function KEEP_body(TimeEntry $entry, array $samples): array
{
    return ['time_entry_id' => $entry->id, 'client_uuid' => (string) Str::uuid(), 'samples' => $samples];
}

/** A running entry, last checked in at 08:40, that the silence sweep has stopped at 08:40. */
function KEEP_serverStopped(Employee $employee, Task $task): TimeEntry
{
    $entry = TimeEntry::factory()->forEmployee($employee)->onTask($task)
        ->running(Carbon::parse('2026-09-24 08:30:00'))->heartbeatAt(Carbon::parse('2026-09-24 08:40:00'))->create();

    app(TimerService::class)->stopAbandoned();

    $entry->refresh();

    expect($entry->isStopped())->toBeTrue()
        ->and(TimerFlag::isServerStop($entry->flag_reason))->toBeTrue();

    return $entry;
}

/* ------------------------------------------------------------------ 1. the closed tab */

it('does not stop the timer when the last tab closes while the extension is checking in', function (): void {
    $entry = TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 08:30:00'))->heartbeatAt(Carbon::now())->create();

    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:59', '08:59')))
        ->assertOk();

    $this->timer->markLeaving($this->tapu, Carbon::parse('2026-09-24 09:00:10'));
    Carbon::setTestNow('2026-09-24 09:00:50');

    expect($this->timer->stopLeft())->toBe([])
        ->and($entry->fresh()->isRunning())->toBeTrue();

    // The extension's next beat lands after the mark and cancels it for good.
    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('09:00', '09:00')))
        ->assertOk();

    Carbon::setTestNow('2026-09-24 09:05:00');

    expect(Cache::get(TimerService::leavingKey((int) $this->tapu->id)))->toBeNull()
        ->and($entry->fresh()->isRunning())->toBeTrue();
});

it('still stops it at the tab close when the extension has gone quiet too', function (): void {
    $entry = TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 08:30:00'))->heartbeatAt(Carbon::now())->create();

    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:59', '08:59')))
        ->assertOk();

    $this->timer->markLeaving($this->tapu, Carbon::parse('2026-09-24 09:00:10'));
    Carbon::setTestNow('2026-09-24 09:03:30');

    expect($this->timer->stopLeft())->toBe([(int) $entry->id]);

    $entry->refresh();

    expect($entry->ended_at->format('H:i:s'))->toBe('09:00:10')
        ->and($entry->flag_reason)->toStartWith('Stopped: the last goodERP tab was closed');
});

/* ------------------------------------------------------- 2. reconnecting after silence */

it('carries on a session the server stopped for silence when the extension proves it kept recording', function (): void {
    $entry = KEEP_serverStopped($this->tapu, $this->task);

    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:40', '08:59')))
        ->assertOk()
        ->assertJsonPath('running.id', $entry->id)
        ->assertJsonPath('accepted', 20)
        ->assertJsonPath('last_stop', null);

    $entry->refresh();

    expect($entry->isRunning())->toBeTrue()
        ->and($entry->flagged_at)->toBeNull()
        ->and($entry->flag_reason)->toBeNull()
        ->and($entry->duration_seconds)->toBeNull()
        ->and(ActivitySample::query()->where('time_entry_id', $entry->id)->count())->toBe(20);
});

it('catches up a long outage over several batches in a row', function (): void {
    $entry = KEEP_serverStopped($this->tapu, $this->task);

    Carbon::setTestNow('2026-09-24 11:00:00');

    // 08:40 → 10:59 is 140 minutes: one batch of 120, then one of 20 — what the extension sends.
    $all = KEEP_minutes('08:40', '10:59');

    $this->withToken($this->token)->postJson('/api/timer/heartbeat', KEEP_body($entry, array_slice($all, 0, 120)))->assertOk();
    $this->withToken($this->token)->postJson('/api/timer/heartbeat', KEEP_body($entry, array_slice($all, 120)))
        ->assertOk()
        ->assertJsonPath('running.id', $entry->id);

    expect($entry->fresh()->isRunning())->toBeTrue()
        ->and(ActivitySample::query()->where('time_entry_id', $entry->id)->count())->toBe(140);
});

it('keeps the stop when the minutes have a hole — the computer slept', function (): void {
    $entry = KEEP_serverStopped($this->tapu, $this->task);

    // Nothing from 08:40 to 08:51: longer than the 5-minute timeout.
    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:52', '08:59')))
        ->assertStatus(409)
        ->assertJsonPath('error', 'entry_not_running')
        ->assertJsonPath('state.last_stop.entry_id', $entry->id)
        ->assertJsonPath('state.last_stop.by_server', true);

    expect($entry->fresh()->isStopped())->toBeTrue();
});

it('never undoes a stop the person pressed', function (): void {
    $entry = TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 08:30:00'))->heartbeatAt(Carbon::parse('2026-09-24 08:40:00'))->create();

    $this->timer->stop($entry, Carbon::parse('2026-09-24 08:40:00'));

    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:40', '08:59')))
        ->assertStatus(409)
        ->assertJsonPath('state.last_stop.reason', null)
        ->assertJsonPath('state.last_stop.by_server', false);

    expect($entry->fresh()->isStopped())->toBeTrue();
});

it('keeps the stop when the person has started another session since', function (): void {
    $entry = KEEP_serverStopped($this->tapu, $this->task);

    TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 08:50:00'))->heartbeatAt(Carbon::now())->create();

    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:40', '08:59')))
        ->assertStatus(409);

    expect($entry->fresh()->isStopped())->toBeTrue();
});

/* ------------------------------------------------ 3. a running entry, silent in between */

it('ends a running entry at its last check-in when the next batch begins after a long silence', function (): void {
    $entry = TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 08:30:00'))->heartbeatAt(Carbon::parse('2026-09-24 08:40:00'))->create();

    // The sweep has not run (nobody was on the site), and the laptop wakes at 08:59.
    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:59', '08:59')))
        ->assertStatus(409)
        ->assertJsonPath('state.last_stop.by_server', true);

    $entry->refresh();

    expect($entry->ended_at->format('H:i'))->toBe('08:40')
        ->and($entry->flag_reason)->toStartWith('Stopped automatically: the timer stopped checking in')
        ->and($entry->duration_seconds)->toBe(600);
});

it('checks a backlog in at the end of its last minute, not at the moment it arrived', function (): void {
    $entry = TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 08:30:00'))->heartbeatAt(Carbon::parse('2026-09-24 08:50:00'))->create();

    Carbon::setTestNow('2026-09-24 09:30:00');

    // A backlog that stops at 08:54: the client was alive to 08:54, not to 09:30.
    $this->withToken($this->token)
        ->postJson('/api/timer/heartbeat', KEEP_body($entry, KEEP_minutes('08:50', '08:54')))
        ->assertOk();

    expect($entry->fresh()->last_heartbeat_at->format('H:i'))->toBe('08:55');
});
