<?php

use App\Models\ActivityDeletion;
use App\Models\ActivityProgram;
use App\Models\ActivitySample;
use App\Models\ActivitySite;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Services\ActivityService;
use App\Services\ExtensionPairingService;
use App\Support\RoleName;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
|--------------------------------------------------------------------------
| Deleting a program or website, and the Windows timer's Activity tab (decision 13-13)
|--------------------------------------------------------------------------
|
| *"ERP - Time ট্যাবে programs আর websites আছে। এগুলা delete করার অপশন থাকলে ভালো হয়।"* Only the
| person, only their own day. The name goes for good; the work time does not change; an Admin sees
| that something was deleted and how long it had.
|
*/

const ADEL_NOW = '2026-09-24 11:00:00';

beforeEach(function (): void {
    Carbon::setTestNow(ADEL_NOW);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(SettingsSeeder::class);

    $this->tapu = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();
    $this->other = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();
    $this->entry = ADEL_day($this->tapu, '2026-09-24');

    $pairing = app(ExtensionPairingService::class);
    $this->desktop = $pairing->exchange($pairing->mintCode($this->tapu->user), 'Windows on DESK-PC', (string) Str::uuid(), 'desktop')['token'];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Sixteen minutes of the day: Photoshop and Steam, canva.com and youtube.com. */
function ADEL_day(Employee $employee, string $date): TimeEntry
{
    $entry = TimeEntry::factory()->forEmployee($employee)->running(Carbon::parse("{$date} 10:00:00"))->heartbeatAt(Carbon::now())->create(['work_date' => $date]);
    $activity = app(ActivityService::class);

    foreach (range(1, 16) as $i) {
        $minute = Carbon::parse("{$date} 10:00:00")->addMinutes($i)->toIso8601String();
        $activity->storeSamples($entry, [['minute' => $minute, 'state' => 'active', 'programs' => [['name' => 'Photoshop', 'seconds' => 20], ['name' => 'Steam', 'seconds' => 40]]]], 'desktop');
        $activity->storeSamples($entry, [['minute' => $minute, 'state' => 'active', 'sites' => [['kind' => 'site', 'host' => 'youtube.com', 'seconds' => 40], ['kind' => 'site', 'host' => 'canva.com', 'seconds' => 20]]]], 'extension');
    }

    return $entry;
}

function ADEL_login(Employee $employee)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return test()->actingAs($employee->user);
}

function ADEL_as(Employee $employee, array $body)
{
    return ADEL_login($employee)->from('/employee/time/activity')->delete('/employee/time/activity/item', $body);
}

it('deletes a program: the name goes, the minutes and the work time stay', function (): void {
    $worked = $this->entry->fresh()->elapsedSeconds();

    ADEL_as($this->tapu, ['date' => '2026-09-24', 'kind' => 'program', 'name' => 'Steam'])->assertRedirect('/employee/time/activity')->assertSessionHas('success');

    expect(ActivityProgram::query()->distinct()->pluck('program')->all())->toBe(['Photoshop'])
        ->and(ActivitySample::query()->count())->toBe(16)
        ->and($this->entry->fresh()->elapsedSeconds())->toBe($worked)
        ->and(ActivityDeletion::query()->sole()->only(['employee_id', 'kind', 'seconds']))->toBe(['employee_id' => $this->tapu->id, 'kind' => 'program', 'seconds' => 640]);

    ADEL_login($this->tapu)->get('/employee/time/activity')->assertInertia(fn (Assert $page) => $page
        ->has('activity.programs', 1)
        ->where('activity.programs.0.share', 33)
        ->where('activity.deleted.programs', ['count' => 1, 'seconds' => 640, 'share' => 67])
        ->where('activity.deleted.sites.count', 0));
});

it('deletes a website, from the day line as well', function (): void {
    ADEL_as($this->tapu, ['date' => '2026-09-24', 'kind' => 'site', 'name' => 'youtube.com'])->assertSessionHas('success');

    expect(ActivitySite::query()->distinct()->pluck('host')->all())->toBe(['canva.com'])
        ->and(collect(app(ActivityService::class)->timeline($this->entry))->pluck('host')->unique()->all())->toBe(['canva.com']);
});

it('tells an Admin that something was deleted and never what', function (): void {
    ADEL_as($this->tapu, ['date' => '2026-09-24', 'kind' => 'site', 'name' => 'youtube.com']);

    $admin = Employee::factory()->forRole(RoleName::ADMIN)->create();
    $admin->user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => Carbon::now()])->save();
    $response = ADEL_login($admin)->get("/admin/time/activity/{$this->tapu->id}?date=2026-09-24")
        ->assertInertia(fn (Assert $page) => $page->where('activity.deleted.sites', ['count' => 1, 'seconds' => 640, 'share' => 67]));

    $log = AuditLog::query()->where('event', 'activity.deleted')->sole();

    expect($response->getContent())->not->toContain('youtube.com')
        ->and(json_encode($log->getAttributes()))->not->toContain('youtube.com')->toContain('640');
});

it('touches the person\'s own day only: not another person, not another day', function (): void {
    ADEL_day($this->other, '2026-09-24');
    $yesterday = ADEL_day(Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create(), '2026-09-23');

    // Whose day it is comes from the sign-in: an id in the request changes nothing.
    ADEL_as($this->tapu, ['date' => '2026-09-24', 'kind' => 'program', 'name' => 'Steam', 'employee_id' => $this->other->id]);
    ADEL_as($this->tapu, ['date' => '2026-09-23', 'kind' => 'program', 'name' => 'Steam'])->assertSessionHas('error');

    expect(ActivityProgram::query()->where('program', 'Steam')->distinct()->pluck('time_entry_id')->sort()->values()->all())
        ->toBe(TimeEntry::query()->whereKeyNot($this->entry->id)->orderBy('id')->pluck('id')->all())
        ->and(ActivityDeletion::query()->count())->toBe(1)
        ->and($yesterday->id)->not->toBe($this->entry->id);
});

it('is refused to every other role, the Admin too', function (RoleName $role): void {
    $person = Employee::factory()->forRole($role)->create();
    $person->user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => Carbon::now()])->save();
    ADEL_as($person, ['date' => '2026-09-24', 'kind' => 'program', 'name' => 'Steam'])->assertForbidden();
    expect(ActivityProgram::query()->where('program', 'Steam')->count())->toBe(16);
})->with([RoleName::ADMIN, RoleName::MANAGER, RoleName::EMPLOYEE, RoleName::ACCOUNTANT]);

it('does not bring a deleted name back when the same minute is sent again', function (): void {
    ADEL_as($this->tapu, ['date' => '2026-09-24', 'kind' => 'program', 'name' => 'Steam']);

    app(ActivityService::class)->storeSamples($this->entry->fresh(), [['minute' => Carbon::parse('2026-09-24 10:05:00')->toIso8601String(), 'state' => 'active', 'programs' => [['name' => 'Steam', 'seconds' => 40]]]], 'desktop');

    expect(ActivityProgram::query()->where('program', 'Steam')->count())->toBe(0);
});

it('gives the Windows timer the caller\'s own day, and the day again after a delete', function (): void {
    ADEL_day($this->other, '2026-09-24');

    $this->withToken($this->desktop)->getJson('/api/timer/activity?date=2026-09-24')->assertOk()
        ->assertJsonPath('activity.date.value', '2026-09-24')
        ->assertJsonPath('activity.summary.active_minutes', 16)
        ->assertJsonPath('activity.programs.0', ['program' => 'Steam', 'seconds' => 640, 'share' => 67])
        ->assertJsonMissingPath('activity.sessions')
        ->assertJsonMissingPath('activity.employee');

    $this->withToken($this->desktop)->postJson('/api/timer/activity/delete', ['date' => '2026-09-24', 'kind' => 'program', 'name' => 'Steam'])->assertOk()
        ->assertJsonCount(1, 'activity.programs')
        ->assertJsonPath('activity.deleted.programs.seconds', 640);

    // Pressed twice: the day as it is, and one deletion.
    $this->withToken($this->desktop)->postJson('/api/timer/activity/delete', ['date' => '2026-09-24', 'kind' => 'program', 'name' => 'Steam'])->assertOk();
    $this->withToken($this->desktop)->postJson('/api/timer/activity/delete', ['date' => '2026-09-24', 'kind' => 'window', 'name' => 'Steam'])->assertUnprocessable();

    expect(ActivityDeletion::query()->count())->toBe(1);
});

it('is forgotten with the day it is about', function (): void {
    ActivityDeletion::query()->create(['employee_id' => $this->tapu->id, 'work_date' => '2026-01-05', 'kind' => 'site', 'seconds' => 60]);
    ActivityDeletion::query()->create(['employee_id' => $this->tapu->id, 'work_date' => '2026-09-24', 'kind' => 'site', 'seconds' => 60]);

    $this->artisan('hq:prune-activity')->assertSuccessful();

    expect(ActivityDeletion::query()->count())->toBe(1);
});
