<?php

use App\Models\ActivityProgram;
use App\Models\ActivitySample;
use App\Models\ActivitySite;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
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
| The goodERP Timer app for Windows (December 2026 issue list, phase 4)
|--------------------------------------------------------------------------
|
| *"outside of chrome other program … oita ki program use kortese oitar exact
| apps/program name lagbe"*. The Windows app uses the extension's API with
| `client: desktop`, and sends the PROGRAM in front each minute — a name, never
| a window title or a path. It runs beside the extension: the extension names
| the websites, the app names the programs, and neither erases the other.
|
*/

const DESK_NOW = '2026-09-24 09:30:00';

beforeEach(function (): void {
    Carbon::setTestNow(DESK_NOW);

    $this->seed(RolePermissionSeeder::class);
    $this->seed(SettingsSeeder::class);

    $this->tapu = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();
    $project = Project::factory()->create(['name' => 'Desktop app project']);
    $this->task = Task::factory()->create(['project_id' => $project->id, 'title' => 'Desktop app task']);
    $this->task->assignees()->attach($this->tapu->id, ['is_primary' => true]);

    $this->entry = TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 09:00:00'))->heartbeatAt(Carbon::now())->create();

    $pairing = app(ExtensionPairingService::class);
    $this->desktop = $pairing->exchange($pairing->mintCode($this->tapu->user), 'Windows on DESK-PC', (string) Str::uuid(), 'desktop')['token'];
    $this->extension = $pairing->exchange($pairing->mintCode($this->tapu->user), 'Chrome on DESK-PC', (string) Str::uuid())['token'];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function DESK_sample(string $hm, string $state = 'active', array $programs = [], array $sites = []): array
{
    return ['minute' => Carbon::parse("2026-09-24 {$hm}:00")->toIso8601String(), 'state' => $state, 'call_source' => $state === 'call' ? 'detected' : null, 'sites' => $sites, 'programs' => $programs];
}

function DESK_body(TimeEntry $entry, array $samples, ?string $client = 'desktop'): array
{
    $body = ['time_entry_id' => $entry->id, 'client_uuid' => (string) Str::uuid(), 'samples' => $samples];

    return $client === null ? $body : $body + ['client' => $client];
}

it('pairs the Windows app as a desktop device through the same code', function (): void {
    $code = app(ExtensionPairingService::class)->mintCode($this->tapu->user);

    $this->postJson('/api/extension/exchange', [
        'code' => $code,
        'device_name' => 'Windows on LAPTOP',
        'install_uuid' => (string) Str::uuid(),
        'client' => 'desktop',
    ])->assertCreated();

    expect(Device::query()->where('name', 'Windows on LAPTOP')->value('kind'))->toBe('desktop');
});

it('stores the programs in front, marks the minute as the desktop app\'s, and says the app is alive', function (): void {
    $this->withToken($this->desktop)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [
            DESK_sample('09:28', 'active', [['name' => 'Microsoft Word', 'seconds' => 45], ['name' => 'Google Chrome', 'seconds' => 15]]),
        ]))
        ->assertOk()
        ->assertJsonPath('accepted', 1)
        ->assertJsonPath('activity.desktop_alive', true);

    expect(ActivityProgram::query()->orderBy('program')->pluck('seconds', 'program')->all())
        ->toBe(['Google Chrome' => 15, 'Microsoft Word' => 45])
        ->and(ActivitySample::query()->sole()->source)->toBe('desktop')
        ->and($this->entry->fresh()->activity_source)->toBe('desktop');
});

it('runs beside the extension: websites and programs both kept, the busier state wins', function (): void {
    $this->withToken($this->extension)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [
            DESK_sample('09:28', 'idle', [], [['kind' => 'site', 'host' => 'docs.google.com', 'seconds' => 20]]),
        ], null))
        ->assertOk();

    app('auth')->forgetGuards();

    $this->withToken($this->desktop)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [
            DESK_sample('09:28', 'call', [['name' => 'Zoom Workplace', 'seconds' => 40]]),
        ]))
        ->assertOk();

    $sample = ActivitySample::query()->sole();

    expect($sample->state->value)->toBe('call')
        ->and(ActivitySite::query()->sole()->host)->toBe('docs.google.com')
        ->and(ActivityProgram::query()->sole()->program)->toBe('Zoom Workplace');

    // And the other way round: a quieter extension minute does not undo the desktop's call.
    app('auth')->forgetGuards();
    $this->withToken($this->extension)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [
            DESK_sample('09:28', 'active', [], [['kind' => 'site', 'host' => 'meet.google.com', 'seconds' => 30]]),
        ], null))
        ->assertOk();

    expect(ActivitySample::query()->sole()->state->value)->toBe('call')
        ->and(ActivitySite::query()->sole()->host)->toBe('meet.google.com')
        ->and(ActivityProgram::query()->sole()->program)->toBe('Zoom Workplace');
});

it('names the websites for somebody without the extension (decision 13-17)', function (): void {
    $samples = array_map(fn (int $i): array => DESK_sample(sprintf('09:%02d', 10 + $i), 'active',
        [['name' => 'Google Chrome', 'seconds' => 60]],
        [['kind' => 'site', 'host' => 'docs.google.com', 'seconds' => 50], ['kind' => 'private', 'host' => '', 'seconds' => 10]]), range(0, 9));

    $this->withToken($this->desktop)->postJson('/api/timer/heartbeat', DESK_body($this->entry, $samples))
        ->assertOk()->assertJsonPath('accepted', 10);
    // The same batch once more, as after a lost answer: nothing is counted twice.
    $this->withToken($this->desktop)->postJson('/api/timer/heartbeat', DESK_body($this->entry, $samples))
        ->assertOk()->assertJsonPath('repeated', 10);

    app('auth')->forgetGuards();

    $this->withoutToken()->actingAs($this->tapu->user)
        ->get('/employee/time/activity?date=2026-09-24')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('activity.programs.0.program', 'Google Chrome')
            ->where('activity.sites.0.host', 'docs.google.com')
            ->where('activity.sites.0.seconds', 500)
            ->where('activity.sites_hidden.count', 1)
            ->where('activity.sessions.0.minutes.0.host', 'docs.google.com'));
});

it('keeps one website list a minute when the app and the extension both run, whoever is first', function (bool $desktopFirst): void {
    // The person was in Edge for 45 seconds; the extension lives in Chrome and only saw the other 15.
    $app = fn () => $this->withToken($this->desktop)->postJson('/api/timer/heartbeat', DESK_body($this->entry, [
        DESK_sample('09:28', 'active', [['name' => 'Microsoft Edge', 'seconds' => 45]], [['kind' => 'site', 'host' => 'canva.com', 'seconds' => 45], ['kind' => 'site', 'host' => 'github.com', 'seconds' => 15]]),
    ]))->assertOk();
    $extension = fn () => $this->withToken($this->extension)->postJson('/api/timer/heartbeat', DESK_body($this->entry, [
        DESK_sample('09:28', 'active', [], [['kind' => 'other_app', 'host' => '', 'seconds' => 45], ['kind' => 'site', 'host' => 'github.com', 'seconds' => 15]]),
    ], null))->assertOk();

    foreach ($desktopFirst ? [$app, $extension] : [$extension, $app] as $send) {
        app('auth')->forgetGuards();
        $send();
    }

    expect(ActivitySite::query()->orderBy('host')->pluck('seconds', 'host')->all())->toBe(['canva.com' => 45, 'github.com' => 15]);
})->with(['the app first' => true, 'the extension first' => false]);

it('takes only a website name from the app, never an address', function (array $site): void {
    $this->withToken($this->desktop)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [DESK_sample('09:28', 'active', [], [$site + ['seconds' => 30]])]))
        ->assertUnprocessable();

    expect(ActivitySite::query()->count())->toBe(0);
})->with([
    'an address' => [['kind' => 'site', 'host' => 'https://bank.com/account']],
    'a path' => [['kind' => 'site', 'host' => 'bank.com/account']],
    'searched words' => [['kind' => 'site', 'host' => 'salary review']],
    'a name on a private window' => [['kind' => 'private', 'host' => 'bank.com']],
    'a url beside it' => [['kind' => 'site', 'host' => 'bank.com', 'url' => 'https://bank.com/account']],
]);

it('refuses a program that looks like a path or a window title', function (string $name): void {
    $this->withToken($this->desktop)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [DESK_sample('09:28', 'active', [['name' => $name, 'seconds' => 30]])]))
        ->assertUnprocessable();

    expect(ActivityProgram::query()->count())->toBe(0);
})->with([
    'a Windows path' => ['C:\\Program Files\\Secret\\app.exe'],
    'a slash path' => ['docs/payroll.xlsx'],
    'a window title' => ['Inbox: salary review'],
    'too long' => [str_repeat('a', 81)],
    'empty' => [''],
]);

it('still refuses a title key anywhere in the batch', function (): void {
    $this->withToken($this->desktop)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [
            DESK_sample('09:28', 'active', [['name' => 'Microsoft Word', 'seconds' => 30, 'title' => 'Payroll.docx']]),
        ]))
        ->assertUnprocessable();
});

it('never lets the web heartbeat overwrite a desktop minute', function (): void {
    $this->withToken($this->desktop)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [DESK_sample('09:30', 'call', [['name' => 'Zoom Workplace', 'seconds' => 30]])]))
        ->assertOk();

    app(ActivityService::class)->recordWebMinute($this->entry->fresh(), Carbon::now());

    $sample = ActivitySample::query()->sole();

    expect($sample->source)->toBe('desktop')
        ->and($sample->state->value)->toBe('call')
        ->and(ActivityProgram::query()->count())->toBe(1);
});

it('shows the day\'s programs on the activity page, with the five-minute floor', function (): void {
    $samples = [];
    foreach (range(0, 5) as $i) {
        $samples[] = DESK_sample(sprintf('09:%02d', 10 + $i), 'active', [['name' => 'Adobe Photoshop', 'seconds' => 60]]);
    }
    $samples[] = DESK_sample('09:20', 'active', [['name' => 'Notepad', 'seconds' => 60]]);

    $this->withToken($this->desktop)->postJson('/api/timer/heartbeat', DESK_body($this->entry, $samples))->assertOk();

    app('auth')->forgetGuards();

    $this->withoutToken()->actingAs($this->tapu->user)
        ->get('/employee/time/activity?date=2026-09-24')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('activity.programs.0.program', 'Adobe Photoshop')
            ->where('activity.programs.0.seconds', 360)
            ->where('activity.programs.0.share', 100)
            ->has('activity.programs', 1)
            ->where('activity.programs_hidden.count', 1)
            ->where('activity.programs_hidden.seconds', 60));
});

it('prunes programs with the rest of the activity', function (): void {
    $this->withToken($this->desktop)
        ->postJson('/api/timer/heartbeat', DESK_body($this->entry, [DESK_sample('09:28', 'active', [['name' => 'Microsoft Word', 'seconds' => 30]])]))
        ->assertOk();

    Carbon::setTestNow(Carbon::parse(DESK_NOW)->addDays(400));

    $this->artisan('hq:prune-activity')->assertSuccessful();

    expect(ActivityProgram::query()->count())->toBe(0);
});
