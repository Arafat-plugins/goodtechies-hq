<?php

use App\Models\ActivityScreenshot;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Employee;
use App\Models\IdleDecision;
use App\Models\Project;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TimeEntryBreak;
use App\Services\ExtensionPairingService;
use App\Services\ScreenshotService;
use App\Services\SettingsService;
use App\Services\TimerService;
use App\Support\RoleName;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| Screenshots from the Windows timer app (decision 13-11), one test or more per agreed rule:
| only while the timer runs, about three an hour, told first, Admin and the person only,
| deleted with their time, blurred, gone after 30 days.
*/

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-24 10:25:00');
    Storage::fake('local');

    $this->seed(RolePermissionSeeder::class);
    $this->seed(SettingsSeeder::class);
    SHOT_switch(true);

    $this->tapu = Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create();
    $this->task = Task::factory()->create(['project_id' => Project::factory()->create()->id]);
    $this->task->assignees()->attach($this->tapu->id, ['is_primary' => true]);

    $this->entry = TimeEntry::factory()->forEmployee($this->tapu)->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 09:00:00'))->heartbeatAt(Carbon::now())->create();

    $pairing = app(ExtensionPairingService::class);
    $this->token = $pairing->exchange($pairing->mintCode($this->tapu->user), 'Windows on SHOT', (string) Str::uuid())['token'];
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function SHOT_switch(bool $on): void
{
    Setting::query()->updateOrCreate(['key' => 'screenshots_enabled'], ['value' => $on]);
    app()->forgetInstance(SettingsService::class);
}

function SHOT_send(int $width = 240, int $height = 135, ?int $entry = null)
{
    return test()->withToken(test()->token)->post('/api/timer/screenshots', [
        'time_entry_id' => $entry ?? test()->entry->id,
        'image' => UploadedFile::fake()->image('s.jpg', $width, $height),
    ], ['Accept' => 'application/json']);
}

function SHOT_told(): void
{
    test()->withToken(test()->token)->postJson('/api/timer/screenshots/notice')->assertOk()->assertJsonPath('screenshots.notice_seen', true);
}

/** A kept picture, as the server keeps one. */
function SHOT_kept(): ActivityScreenshot
{
    SHOT_told();
    SHOT_send()->assertCreated();

    return ActivityScreenshot::query()->sole();
}

function SHOT_user(RoleName $role)
{
    // The bearer token of the upload must not follow into the browser's requests.
    test()->flushHeaders();
    app('auth')->forgetGuards();

    $user = Employee::factory()->forRole($role)->create()->user;
    $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

    return $user;
}

function SHOT_as($user)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return test()->actingAs($user);
}

it('is off until an Admin turns it on', function (): void {
    expect(SettingsSeeder::DEFAULTS['screenshots_enabled'])->toBeFalse();

    SHOT_told();
    SHOT_switch(false);

    $this->withToken($this->token)->getJson('/api/timer/state')->assertOk()->assertJsonPath('screenshots.enabled', false);
    SHOT_send()->assertStatus(409)->assertJsonPath('error', 'screenshots_off');

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('takes nothing before the person has confirmed the notice on that computer', function (): void {
    $this->withToken($this->token)->getJson('/api/timer/state')->assertOk()
        ->assertJsonPath('screenshots.enabled', true)->assertJsonPath('screenshots.notice_seen', false);

    SHOT_send()->assertStatus(409)->assertJsonPath('error', 'notice_not_seen');
    expect(Storage::disk('local')->allFiles())->toBe([]);

    SHOT_told();
    expect(Device::query()->sole()->screenshots_notice_at)->not->toBeNull();
    SHOT_send()->assertCreated()->assertJsonPath('kept', true);
});

it('takes nothing on a break or after End day', function (): void {
    SHOT_told();
    $timer = app(TimerService::class);

    $timer->pause($this->entry->fresh());
    SHOT_send()->assertStatus(409)->assertJsonPath('error', 'entry_not_running');

    $timer->stop($this->entry->fresh());
    SHOT_send()->assertStatus(409)->assertJsonPath('error', 'entry_not_running');

    expect(ActivityScreenshot::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('keeps one per 20 minutes, dated by the server', function (): void {
    $shot = SHOT_kept();

    expect($shot->taken_at->format('H:i'))->toBe('10:25')->and($shot->slot_at->format('H:i'))->toBe('10:20');

    Carbon::setTestNow('2026-09-24 10:39:00');
    SHOT_send()->assertOk()->assertJsonPath('kept', false);

    Carbon::setTestNow('2026-09-24 10:41:00');
    SHOT_send()->assertCreated();

    expect(ActivityScreenshot::query()->count())->toBe(2)->and(Storage::disk('local')->allFiles())->toHaveCount(2);
});

it('refuses a picture that was not blurred, and a file that is not a picture', function (): void {
    SHOT_told();

    SHOT_send(1920, 1080)->assertStatus(422);
    $this->withToken($this->token)->post('/api/timer/screenshots', [
        'time_entry_id' => $this->entry->id,
        'image' => UploadedFile::fake()->createWithContent('s.jpg', '<?php echo 1;'),
    ], ['Accept' => 'application/json'])->assertStatus(422);

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('does not take a picture for somebody else\'s session', function (): void {
    SHOT_told();
    $other = TimeEntry::factory()->forEmployee(Employee::factory()->forRole(RoleName::REMOTE_EMPLOYEE)->create())->onTask($this->task)
        ->running(Carbon::parse('2026-09-24 09:00:00'))->create();

    SHOT_send(entry: $other->id)->assertStatus(404)->assertJsonPath('error', 'entry_not_found');
});

it('shows the picture to the person and an Admin, and is a 404 to everybody else', function (): void {
    $url = '/time/screenshots/'.SHOT_kept()->id;

    foreach ([RoleName::MANAGER, RoleName::EMPLOYEE, RoleName::REMOTE_EMPLOYEE, RoleName::ACCOUNTANT] as $role) {
        SHOT_as(SHOT_user($role))->get($url)->assertNotFound();
    }

    foreach ([$this->tapu->user, SHOT_user(RoleName::ADMIN)] as $user) {
        $response = SHOT_as($user)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        expect($response->headers->get('Cache-Control'))->toContain('no-store');
    }

    test()->flushHeaders();
    app('auth')->forgetGuards();
    auth('web')->logout();
    $this->get($url)->assertRedirect('/login');
});

it('lists the day for the person and an Admin; only the person may delete', function (): void {
    $shot = SHOT_kept();
    $service = app(ScreenshotService::class);
    $day = fn ($user) => $service->forDay($user, $this->tapu, Carbon::today());

    expect($day($this->tapu->user))->toMatchArray(['can_delete' => true, 'notice_seen' => true])
        ->and($day($this->tapu->user)['items'][0]['id'])->toBe($shot->id)
        ->and($day(SHOT_user(RoleName::ADMIN)))->toMatchArray(['can_delete' => false])
        ->and($day(SHOT_user(RoleName::MANAGER)))->toBeNull()
        ->and($day(SHOT_user(RoleName::REMOTE_EMPLOYEE)))->toBeNull();

    SHOT_as(SHOT_user(RoleName::REMOTE_EMPLOYEE))->delete('/employee/time/screenshots/'.$shot->id)->assertNotFound();
    SHOT_as(SHOT_user(RoleName::ADMIN))->delete('/employee/time/screenshots/'.$shot->id)->assertForbidden();

    expect($shot->fresh()->deleted_at)->toBeNull();
});

it('deletes the picture with its 20 minutes of a finished session, once, and leaves the trace', function (): void {
    $shot = SHOT_kept();
    Carbon::setTestNow('2026-09-24 11:00:00');
    $this->entry->forceFill(['last_heartbeat_at' => Carbon::now()])->save();
    app(TimerService::class)->stop($this->entry->fresh());
    expect($this->entry->fresh()->duration_seconds)->toBe(7200);

    SHOT_as($this->tapu->user)->delete('/employee/time/screenshots/'.$shot->id)->assertRedirect();
    SHOT_as($this->tapu->user)->delete('/employee/time/screenshots/'.$shot->id)->assertRedirect();

    $entry = $this->entry->fresh();
    expect($entry->duration_seconds)->toBe(6000)
        ->and($entry->discarded_seconds)->toBe(1200)
        ->and((int) $this->task->fresh()->tracked_seconds)->toBe(6000)
        ->and($shot->fresh())->path->toBeNull()->removed_seconds->toBe(1200)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(AuditLog::query()->where('event', 'screenshot.deleted')->count())->toBe(1);

    SHOT_as($this->tapu->user)->get('/time/screenshots/'.$shot->id)->assertNotFound();

    $seen = app(ScreenshotService::class)->forDay(SHOT_user(RoleName::ADMIN), $this->tapu, Carbon::today())['items'][0];
    expect($seen['deleted_at'])->not->toBeNull()->and($seen['removed_seconds'])->toBe(1200);
});

it('takes only counted time: not a break, not idle time already discarded, not the time to come', function (): void {
    $shot = SHOT_kept(); // 10:20 to 10:40
    Carbon::setTestNow('2026-09-24 10:36:00');

    TimeEntryBreak::query()->create(['time_entry_id' => $this->entry->id, 'employee_id' => $this->tapu->id,
        'started_at' => '2026-09-24 10:26:00', 'ended_at' => '2026-09-24 10:30:00', 'reason' => 'prayer']);
    IdleDecision::query()->create(['time_entry_id' => $this->entry->id, 'idle_from' => '2026-09-24 10:29:00', 'idle_to' => '2026-09-24 10:32:00',
        'decision' => 'discard', 'discarded_seconds' => 180, 'source' => 'extension', 'decided_at' => Carbon::now()]);

    // 10:20–10:26 and 10:32–10:36.
    expect(app(ScreenshotService::class)->delete($shot, $this->tapu->user))->toBe(600)
        ->and((int) $this->entry->fresh()->paused_seconds)->toBe(600)
        ->and($this->entry->fresh()->isRunning())->toBeTrue();
});

it('takes the time from both sessions when the task changed inside the 20 minutes', function (): void {
    $shot = SHOT_kept();
    Carbon::setTestNow('2026-09-24 10:30:00');
    $this->entry->forceFill(['last_heartbeat_at' => Carbon::now()])->save();
    app(TimerService::class)->switchTo($this->tapu, null, (string) Str::uuid());
    Carbon::setTestNow('2026-09-24 10:50:00');

    expect(app(ScreenshotService::class)->delete($shot, $this->tapu->user))->toBe(1200)
        ->and((int) $this->entry->fresh()->duration_seconds)->toBe(80 * 60);
});

it('takes the rest of the 20 minutes when they are over, once', function (): void {
    $shot = SHOT_kept(); // 10:25, for 10:20 to 10:40
    app(ScreenshotService::class)->delete($shot, $this->tapu->user);
    expect($shot->fresh()->removed_seconds)->toBe(300);

    Carbon::setTestNow('2026-09-24 10:39:00');
    expect(app(ScreenshotService::class)->settle())->toBe(0);

    Carbon::setTestNow('2026-09-24 10:41:00');
    $this->entry->forceFill(['last_heartbeat_at' => Carbon::now()])->save();
    $this->artisan('hq:timer-watchdog')->assertSuccessful();
    $this->artisan('hq:timer-watchdog')->assertSuccessful();

    expect($shot->fresh()->removed_seconds)->toBe(1200)
        ->and((int) $this->entry->fresh()->paused_seconds)->toBe(1200)
        ->and($this->entry->fresh()->isRunning())->toBeTrue();
});

it('is gone after 30 days, picture and row, and any picture left without a row', function (): void {
    $shot = SHOT_kept();
    $path = $shot->path;
    $old = Carbon::now()->subDays(31)->getTimestamp();

    $shot->forceFill(['taken_at' => Carbon::now()->subDays(31)])->save();
    Storage::disk('local')->put('screenshots/9/orphan.jpg', 'x');
    Storage::disk('local')->put('screenshots/9/new.jpg', 'x');
    Storage::disk('local')->put('files/kept.pdf', 'x');
    foreach ([$path => $old, 'screenshots/9/orphan.jpg' => $old, 'files/kept.pdf' => $old, 'screenshots/9/new.jpg' => Carbon::now()->getTimestamp()] as $file => $at) {
        touch(Storage::disk('local')->path($file), $at);
    }

    // Before the night's clean-up it is already out of reach.
    SHOT_as($this->tapu->user)->get('/time/screenshots/'.$shot->id)->assertNotFound();

    $this->artisan('hq:prune-activity')->assertSuccessful();

    expect(ActivityScreenshot::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toEqualCanonicalizing(['files/kept.pdf', 'screenshots/9/new.jpg']);
});
