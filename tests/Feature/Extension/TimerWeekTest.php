<?php

use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Services\ExtensionPairingService;
use App\Support\RoleName;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| GET /api/timer/week — the Windows timer's "Tracker hours" chart
|--------------------------------------------------------------------------
|
| One week of the caller's own counted hours, per day and per project. The
| rule is the one `today.counted_seconds` uses, and the person comes from the
| token: there is no way to ask for somebody else's week.
|
*/

const WEEK_NOW = '2026-09-24 15:00:00'; // a Thursday

beforeEach(function (): void {
    Carbon::setTestNow(WEEK_NOW);

    $this->seed(RolePermissionSeeder::class);
    $this->seed(SettingsSeeder::class);

    $this->tapu = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();
    $this->other = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();

    $this->website = Task::factory()->create(['project_id' => Project::factory()->create(['name' => 'Website'])->id]);
    $this->mobile = Task::factory()->create(['project_id' => Project::factory()->create(['name' => 'Mobile app'])->id]);

    $pairing = app(ExtensionPairingService::class);
    $this->token = $pairing->exchange($pairing->mintCode($this->tapu->user), 'Windows on DESK', (string) Str::uuid(), 'desktop')['token'];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function WEEK_entry(Employee $employee, Task $task, string $date, int $seconds, bool $approved = true): TimeEntry
{
    $factory = TimeEntry::factory()->forEmployee($employee)->onTask($task)->on(Carbon::parse($date));

    return ($approved ? $factory->approved() : $factory->manual())->create(['duration_seconds' => $seconds]);
}

it('sums the caller\'s counted hours per day and per project, Monday to Sunday', function (): void {
    WEEK_entry($this->tapu, $this->website, '2026-09-21', 3600);     // Monday
    WEEK_entry($this->tapu, $this->mobile, '2026-09-21', 1800);
    WEEK_entry($this->tapu, $this->website, '2026-09-23', 7200);     // Wednesday
    WEEK_entry($this->tapu, $this->website, '2026-09-20', 9999);     // last Sunday: not this week

    $week = $this->withToken($this->token)->getJson('/api/timer/week')->assertOk()->json('week');

    expect($week['start'])->toBe('2026-09-21')
        ->and($week['end'])->toBe('2026-09-27')
        ->and($week['offset'])->toBe(0)
        ->and($week['total_seconds'])->toBe(12600)
        ->and($week['days'])->toHaveCount(7)
        ->and($week['days'][0])->toBe(['date' => '2026-09-21', 'seconds' => 5400, 'projects' => [
            ['name' => 'Website', 'seconds' => 3600],
            ['name' => 'Mobile app', 'seconds' => 1800],
        ]])
        ->and($week['days'][1]['seconds'])->toBe(0)
        ->and($week['days'][2]['seconds'])->toBe(7200)
        ->and($week['projects'])->toBe([
            ['name' => 'Website', 'seconds' => 10800],
            ['name' => 'Mobile app', 'seconds' => 1800],
        ]);
});

it('leaves out hours that are not counted yet, and other people\'s hours', function (): void {
    WEEK_entry($this->tapu, $this->website, '2026-09-22', 3600);
    WEEK_entry($this->tapu, $this->website, '2026-09-22', 1200, approved: false); // waiting for approval
    WEEK_entry($this->other, $this->website, '2026-09-22', 8000);                  // somebody else
    TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->mobile)->running(Carbon::parse('2026-09-24 14:00:00'))->create();

    $week = $this->withToken($this->token)->getJson('/api/timer/week')->assertOk()->json('week');

    expect($week['total_seconds'])->toBe(3600)
        ->and($week['days'][1]['seconds'])->toBe(3600)
        ->and($week['projects'])->toBe([['name' => 'Website', 'seconds' => 3600]]);
});

it('has no parameter that names a person', function (): void {
    WEEK_entry($this->other, $this->website, '2026-09-22', 8000);

    $week = $this->withToken($this->token)
        ->getJson('/api/timer/week?employee_id='.$this->other->id.'&user_id='.$this->other->user_id)
        ->assertOk()->json('week');

    expect($week['total_seconds'])->toBe(0);
});

it('goes back a week with offset, and never into the future', function (): void {
    WEEK_entry($this->tapu, $this->website, '2026-09-15', 3600);

    $last = $this->withToken($this->token)->getJson('/api/timer/week?offset=-1')->assertOk()->json('week');
    expect($last['start'])->toBe('2026-09-14')->and($last['total_seconds'])->toBe(3600);

    $future = $this->withToken($this->token)->getJson('/api/timer/week?offset=3')->assertOk()->json('week');
    expect($future['start'])->toBe('2026-09-21')->and($future['offset'])->toBe(0);

    $far = $this->withToken($this->token)->getJson('/api/timer/week?offset=-999')->assertOk()->json('week');
    expect($far['offset'])->toBe(-52);
});

it('refuses without a timer token', function (): void {
    $this->getJson('/api/timer/week')->assertUnauthorized();

    // Signed in but not a remote timer user: the `remote-timer` gate every timer route sits behind.
    $office = Employee::factory()->forRole(RoleName::EMPLOYEE)->create();
    $this->actingAs($office->user)->getJson('/api/timer/week')->assertForbidden();
})->group('permissions');
