<?php

use App\Models\EarlyFinishReason;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Project;
use App\Models\Schedule;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TimeEntryBreak;
use App\Models\User;
use App\Services\ExtensionPairingService;
use App\Services\SettingsService;
use App\Services\TimerService;
use App\Services\WorkDayService;
use App\Support\BreakReason;
use App\Support\RoleName;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| The remote MAIN timer (December 2026, decision 13-03)
|--------------------------------------------------------------------------
|
| *"time tracker a shudhu time tracking hobe . and break neyar karon gula
| thakbe . and kono din early checkout diye thakle porerdin timetraker on
| korar shomoy just reason likhte hobe . … main timer on ache and jekono task
| a time traker on korle kothokhon oita korse oita thakbe"*.
|
| One main timer: "Start work" with no task is GENERAL WORK, ▶ on a task
| switches the time to it, stopping the task goes back to general work. A
| break says why. A short last day asks for a reason before the next start.
|
*/

const MAIN_NOW = '2026-09-24 10:00:00'; // a Thursday; the 23rd is a Wednesday

beforeEach(function (): void {
    Carbon::setTestNow(MAIN_NOW);

    $this->seed(RolePermissionSeeder::class);
    $this->seed(SettingsSeeder::class);

    $this->tapu = MAIN_remote();
    $project = Project::factory()->create(['name' => 'Website']);
    $this->task = Task::factory()->create(['project_id' => $project->id, 'title' => 'Landing page']);
    $this->task->assignees()->attach($this->tapu->id, ['is_primary' => true]);

    $pairing = app(ExtensionPairingService::class);
    $this->token = $pairing->exchange($pairing->mintCode($this->tapu->user), 'Windows on DESK', (string) Str::uuid(), 'desktop')['token'];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function MAIN_remote(string $hours = '5.00'): Employee
{
    $employee = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();

    Schedule::create([
        'employee_id' => $employee->id,
        'working_days' => ['sun', 'mon', 'tue', 'wed', 'thu'],
        'working_hours_per_day' => $hours,
        'start_time' => null,
        'office_or_remote' => 'remote',
    ]);

    return $employee->fresh(['schedule', 'user']);
}

/** A finished, counted stretch on `$date`. */
function MAIN_day(Employee $employee, Task $task, string $date, int $seconds): TimeEntry
{
    return TimeEntry::factory()->forEmployee($employee)->onTask($task)->on(Carbon::parse($date))->approved()
        ->create(['duration_seconds' => $seconds]);
}

/** Move the clock on with the client checking in, as a running app does every minute. */
function MAIN_at(int $minutes): void
{
    Carbon::setTestNow(Carbon::parse(MAIN_NOW)->addMinutes($minutes));
    TimeEntry::query()->open()->update(['last_heartbeat_at' => Carbon::now()]);
}

function MAIN_start(mixed $test, ?int $taskId = null, array $extra = []): TestResponse
{
    return $test->withToken($test->token)->postJson('/api/timer/start', ['task_id' => $taskId, 'client_uuid' => (string) Str::uuid(), ...$extra]);
}

/* ============================================================== general work and tasks */

it('starts work with no task as general work that counts', function (): void {
    $state = MAIN_start($this)->assertOk()->json();

    $entry = TimeEntry::query()->sole();
    expect($entry->task_id)->toBeNull()
        ->and($entry->project_id)->toBeNull()
        ->and($entry->counts_toward_hours)->toBeTrue()
        ->and($state['running']['id'])->toBe($entry->id)
        ->and($state['running']['task'])->toBeNull();
});

it('switches the main timer to a task and back to general work without a gap', function (): void {
    MAIN_start($this)->assertOk();

    MAIN_at(20);
    MAIN_start($this, $this->task->id)->assertOk();

    MAIN_at(50);
    MAIN_start($this, null)->assertOk();

    $rows = TimeEntry::query()->orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows[0]->task_id)->toBeNull()
        ->and($rows[0]->duration_seconds)->toBe(1200)
        ->and($rows[1]->task_id)->toBe($this->task->id)
        ->and($rows[1]->project_id)->toBe($this->task->project_id)
        ->and($rows[1]->duration_seconds)->toBe(1800)
        ->and($rows[2]->task_id)->toBeNull()
        ->and($rows[2]->ended_at)->toBeNull()
        ->and($rows[1]->started_at->equalTo($rows[0]->ended_at))->toBeTrue()
        ->and($rows[2]->started_at->equalTo($rows[1]->ended_at))->toBeTrue()
        ->and($this->task->fresh()->tracked_seconds)->toBe(1800);

    $byTask = $this->withToken($this->token)->getJson('/api/timer/state')->json('today.by_task');
    expect($byTask)->toBe([
        ['task_id' => $this->task->id, 'title' => 'Landing page', 'project' => 'Website', 'seconds' => 1800],
        ['task_id' => null, 'title' => null, 'project' => null, 'seconds' => 1200],
    ]);
});

it('stops the task, not the day, from a task card', function (): void {
    MAIN_start($this, $this->task->id)->assertOk();

    $this->actingAs($this->tapu->user)->post('/task-timer/stop')->assertRedirect();

    $open = TimeEntry::query()->open()->sole();
    expect($open->task_id)->toBeNull()
        ->and(TimeEntry::query()->stopped()->sole()->task_id)->toBe($this->task->id);
});

it('ends the day from the main timer', function (): void {
    $id = MAIN_start($this)->json('running.id');

    $this->withToken($this->token)->postJson('/api/timer/stop', ['time_entry_id' => $id])->assertOk()->assertJsonPath('running', null);

    expect(TimeEntry::query()->open()->count())->toBe(0);
});

/* ============================================================== breaks */

it('records a break with its reason and takes it out of the hours', function (): void {
    $id = MAIN_start($this)->json('running.id');

    MAIN_at(60);
    $state = $this->withToken($this->token)->postJson('/api/timer/pause', ['time_entry_id' => $id, 'reason' => 'lunch'])->assertOk()->json();
    expect($state['break'])->toMatchArray(['reason' => 'lunch', 'label' => 'Lunch'])
        ->and(collect($state['break_reasons'])->pluck('code')->all())->toBe(['lunch', 'prayer', 'rest', 'personal', 'other']);

    Carbon::setTestNow(Carbon::parse(MAIN_NOW)->addMinutes(90));
    $this->withToken($this->token)->postJson('/api/timer/resume', ['time_entry_id' => $id])->assertOk()->assertJsonPath('break', null);

    MAIN_at(120);
    $this->withToken($this->token)->postJson('/api/timer/stop', ['time_entry_id' => $id])->assertOk();

    $break = TimeEntryBreak::query()->sole();
    expect($break->reason)->toBe('lunch')
        ->and($break->employee_id)->toBe($this->tapu->id)
        ->and($break->started_at->equalTo(Carbon::parse(MAIN_NOW)->addHour()))->toBeTrue()
        ->and($break->ended_at->equalTo(Carbon::parse(MAIN_NOW)->addMinutes(90)))->toBeTrue()
        ->and(TimeEntry::query()->sole()->duration_seconds)->toBe(5400);
});

it('needs a note for an "other" break, and refuses an unknown reason', function (): void {
    $id = MAIN_start($this)->json('running.id');

    $this->withToken($this->token)->postJson('/api/timer/pause', ['time_entry_id' => $id, 'reason' => 'other'])->assertUnprocessable();
    $this->withToken($this->token)->postJson('/api/timer/pause', ['time_entry_id' => $id, 'reason' => 'auto'])->assertUnprocessable();
    $this->withToken($this->token)->postJson('/api/timer/pause', ['time_entry_id' => $id, 'reason' => 'other', 'note' => 'Electricity went out'])->assertOk();

    expect(TimeEntryBreak::query()->sole()->only(['reason', 'note']))->toBe(['reason' => 'other', 'note' => 'Electricity went out']);
});

it('closes the break when the day ends during it', function (): void {
    $id = MAIN_start($this)->json('running.id');
    Carbon::setTestNow(Carbon::parse(MAIN_NOW)->addHour());
    $this->withToken($this->token)->postJson('/api/timer/pause', ['time_entry_id' => $id, 'reason' => 'prayer'])->assertOk();

    Carbon::setTestNow(Carbon::parse(MAIN_NOW)->addMinutes(75));
    $this->withToken($this->token)->postJson('/api/timer/stop', ['time_entry_id' => $id])->assertOk();

    expect(TimeEntryBreak::query()->sole()->ended_at->equalTo(Carbon::parse(MAIN_NOW)->addMinutes(75)))->toBeTrue();
});

it('marks a pause the system makes as automatic, and still accepts an older client\'s pause without a reason', function (): void {
    $entry = TimeEntry::query()->findOrFail(MAIN_start($this)->json('running.id'));

    app(TimerService::class)->pause($entry, null, BreakReason::Auto);
    expect(TimeEntryBreak::query()->sole()->reason)->toBe('auto');
    app(TimerService::class)->resume($entry->fresh());

    $this->withToken($this->token)->postJson('/api/timer/pause', ['time_entry_id' => $entry->id])->assertOk()->assertJsonPath('break.label', 'Break');
});

/* ============================================================== an early finish */

it('asks why yesterday ended early before today\'s work starts, then remembers the answer', function (): void {
    MAIN_day($this->tapu, $this->task, '2026-09-23', 2 * 3600);

    $state = $this->withToken($this->token)->getJson('/api/timer/state')->json();
    expect($state['early_finish'])->toBe(['date' => '2026-09-23', 'worked_seconds' => 7200, 'target_seconds' => 18000]);

    MAIN_start($this)->assertUnprocessable()
        ->assertJsonPath('error', 'early_reason_required')
        ->assertJsonPath('early_finish.date', '2026-09-23');
    expect(TimeEntry::query()->open()->count())->toBe(0);

    MAIN_start($this, null, ['early_reason' => 'Doctor appointment in the afternoon'])->assertOk()->assertJsonPath('early_finish', null);

    $reason = EarlyFinishReason::query()->sole();
    expect($reason->work_date->toDateString())->toBe('2026-09-23')
        ->and($reason->reason)->toBe('Doctor appointment in the afternoon')
        ->and($reason->worked_seconds)->toBe(7200)
        ->and($reason->target_seconds)->toBe(18000);

    // Asked once: the next start that day is not asked again.
    $id = TimeEntry::query()->open()->sole()->id;
    $this->withToken($this->token)->postJson('/api/timer/stop', ['time_entry_id' => $id])->assertOk();
    MAIN_start($this)->assertOk();
});

it('asks from the website and a task card too', function (): void {
    MAIN_day($this->tapu, $this->task, '2026-09-23', 3600);

    $this->actingAs($this->tapu->user)->post('/employee/time/start', ['client_uuid' => (string) Str::uuid()])
        ->assertSessionHasErrors('early_reason');
    $this->actingAs($this->tapu->user)->post('/tasks/'.$this->task->id.'/timer', ['client_uuid' => (string) Str::uuid()])
        ->assertSessionHasErrors('early_reason');
    expect(TimeEntry::query()->open()->count())->toBe(0);

    $this->actingAs($this->tapu->user)->post('/tasks/'.$this->task->id.'/timer', ['client_uuid' => (string) Str::uuid(), 'early_reason' => 'Power cut'])
        ->assertSessionHasNoErrors();
    expect(TimeEntry::query()->open()->sole()->task_id)->toBe($this->task->id);
});

it('does not ask when the last day met the target, within five minutes', function (): void {
    MAIN_day($this->tapu, $this->task, '2026-09-23', 5 * 3600 - 240);

    MAIN_start($this)->assertOk();
});

it('does not ask about a holiday, a day off or a day with no hours', function (): void {
    Holiday::create(['date' => '2026-09-23', 'name' => 'Agency Day']);
    MAIN_day($this->tapu, $this->task, '2026-09-23', 600);
    MAIN_start($this)->assertOk();
    TimeEntry::query()->delete();

    MAIN_day($this->tapu, $this->task, '2026-09-18', 600); // a Friday, not on the schedule
    MAIN_start($this)->assertOk();
});

it('asks only about the last day worked, and not one weeks ago', function (): void {
    MAIN_day($this->tapu, $this->task, '2026-09-21', 3600);  // short Monday …
    MAIN_day($this->tapu, $this->task, '2026-09-22', 18000); // … but Tuesday was full
    MAIN_start($this)->assertOk();
    TimeEntry::query()->delete();

    MAIN_day($this->tapu, $this->task, '2026-09-01', 600);
    MAIN_start($this)->assertOk();
});

it('never asks an office person, and never without a target', function (): void {
    // A schedule always carries daily hours, so "no target" is a person with no schedule.
    $noTarget = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();
    MAIN_day($noTarget, $this->task, '2026-09-23', 600);
    expect(app(WorkDayService::class)->earlyFinishOwed($noTarget))->toBeNull();

    $office = Employee::factory()->forRole(RoleName::EMPLOYEE)->create();
    MAIN_day($office, $this->task, '2026-09-23', 600);
    expect(app(WorkDayService::class)->earlyFinishOwed($office))->toBeNull();
});

/* ============================================================== privacy */

it('shows a person only their own break and early finish', function (): void {
    $other = MAIN_remote();
    MAIN_day($other, $this->task, '2026-09-23', 600);
    $otherEntry = TimeEntry::factory()->forEmployee($other)->onTask($this->task)->running(Carbon::parse('2026-09-24 09:00:00'))->create();
    app(TimerService::class)->pause($otherEntry, null, BreakReason::Personal);

    $state = $this->withToken($this->token)->getJson('/api/timer/state')->assertOk()->json();

    expect($state['running'])->toBeNull()
        ->and($state['break'])->toBeNull()
        ->and($state['early_finish'])->toBeNull();

    // And cannot pause or end somebody else's day.
    $this->withToken($this->token)->postJson('/api/timer/pause', ['time_entry_id' => $otherEntry->id, 'reason' => 'lunch'])->assertNotFound();
})->group('permissions');

/* ============================================================== added time (decision 13-05) */

function MAIN_add(mixed $test, string $from, string $to, array $extra = []): TestResponse
{
    return $test->withToken($test->token)->postJson('/api/timer/entries', [
        'started_at' => Carbon::parse($from)->toIso8601String(), 'ended_at' => Carbon::parse($to)->toIso8601String(),
        'reason' => 'Forgot to start the timer', ...$extra,
    ]);
}

it('adds forgotten time as general work that counts only once an Admin accepts it', function (): void {
    // Whatever the setting says: the client asked for an Admin's yes.
    Setting::query()->where('key', 'manual_time_requires_approval')->update(['value' => json_encode(false)]);
    Cache::flush();
    expect((bool) app(SettingsService::class)->get('manual_time_requires_approval'))->toBeFalse();

    MAIN_add($this, '2026-09-24 08:00', '2026-09-24 09:30')->assertCreated()
        ->assertJsonPath('today.counted_seconds', 0)
        ->assertJsonPath('waiting_seconds', 5400);

    $entry = TimeEntry::query()->sole();
    expect($entry->task_id)->toBeNull()->and($entry->awaitsApproval())->toBeTrue()->and($entry->reason)->toBe('Forgot to start the timer');

    app(TimerService::class)->approve($entry, User::factory()->create());

    $this->withToken($this->token)->getJson('/api/timer/state')
        ->assertJsonPath('today.counted_seconds', 5400)
        ->assertJsonPath('waiting_seconds', 0);
});

it('can add the time to one of their tasks, and to nobody else\'s', function (): void {
    MAIN_add($this, '2026-09-23 14:00', '2026-09-23 15:00', ['task_id' => $this->task->id])->assertCreated();
    expect(TimeEntry::query()->sole()->project_id)->toBe($this->task->project_id);

    $foreign = Task::factory()->create();
    MAIN_add($this, '2026-09-23 16:00', '2026-09-23 17:00', ['task_id' => $foreign->id])->assertNotFound();
})->group('permissions');

it('refuses time that is already recorded, still running, in the future, too old or unexplained', function (): void {
    MAIN_day($this->tapu, $this->task, '2026-09-23', 3600); // 10:00–11:00
    MAIN_add($this, '2026-09-23 10:30', '2026-09-23 12:00')->assertUnprocessable()->assertJsonPath('error', 'time_overlaps');
    MAIN_add($this, '2026-09-23 11:00', '2026-09-23 12:00')->assertCreated();   // touching is not overlapping
    MAIN_add($this, '2026-09-23 11:30', '2026-09-23 11:45')->assertUnprocessable(); // waiting time too

    MAIN_start($this, null, ['early_reason' => 'Doctor']);
    MAIN_add($this, '2026-09-24 09:50', '2026-09-24 10:00')->assertCreated();
    Carbon::setTestNow('2026-09-24 11:00:00');
    MAIN_add($this, '2026-09-24 10:10', '2026-09-24 10:40')->assertUnprocessable()->assertJsonPath('error', 'time_overlaps');
    MAIN_add($this, '2026-09-25 10:00', '2026-09-25 11:00')->assertUnprocessable();
    MAIN_add($this, '2026-08-01 10:00', '2026-08-01 11:00')->assertUnprocessable();
    MAIN_add($this, '2026-09-22 10:00', '2026-09-22 09:00')->assertUnprocessable();
    MAIN_add($this, '2026-09-22 10:00', '2026-09-22 11:00', ['reason' => ''])->assertUnprocessable();
});

it('lets somebody add time where another person has some', function (): void {
    MAIN_day(MAIN_remote(), $this->task, '2026-09-23', 3600);
    MAIN_add($this, '2026-09-23 10:00', '2026-09-23 11:00')->assertCreated()->assertJsonPath('waiting_seconds', 3600);
})->group('permissions');

it('counts today\'s finished breaks, without the system\'s idle pauses', function (): void {
    $id = MAIN_start($this)->json('running.id');
    $timer = app(TimerService::class);

    foreach ([[30, 45, BreakReason::Lunch], [50, 60, BreakReason::Auto], [70, 75, null]] as [$from, $to, $why]) {
        MAIN_at($from);
        $timer->pause(TimeEntry::query()->find($id), null, $why);
        MAIN_at($to);
        $timer->resume(TimeEntry::query()->find($id));
    }

    $this->withToken($this->token)->getJson('/api/timer/state')->assertJsonPath('today.break_seconds', 20 * 60);
});
