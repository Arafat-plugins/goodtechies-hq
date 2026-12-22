<?php

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\User;
use App\Support\RoleName;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

/*
|--------------------------------------------------------------------------
| /holidays — the company calendar, read-only, for everybody but the Admin
|--------------------------------------------------------------------------
|
| December 2026 issue list, phase 1: employees could not see the holidays.
| The list is the same fact for the whole company, so every role reads the
| same rows; nobody here can write, and an Admin is sent to the screen that
| can.
|
*/

beforeEach(function (): void {
    $this->seed();

    $this->admin = User::where('email', 'shahadat@goodtechies.test')->firstOrFail();
    $this->tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();
    $this->yaseen = User::where('email', 'yaseen@goodtechies.test')->firstOrFail();
    $this->accountant = User::where('email', 'accountant@goodtechies.test')->firstOrFail();
    $this->manager = Employee::factory()->forRole(RoleName::MANAGER)->create()->user;

    $this->year = (int) Carbon::today(config('app.timezone'))->year;
});

it('shows every non-Admin role the same year of holidays, with nothing they may change', function (): void {
    $expected = Holiday::query()
        ->whereBetween('date', ["{$this->year}-01-01", "{$this->year}-12-31"])
        ->count();

    expect($expected)->toBeGreaterThan(0);

    foreach ([$this->yaseen, $this->tapu, $this->manager, $this->accountant] as $user) {
        $this->actingAs($user)
            ->get('/holidays')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Shared/Holidays')
                ->where('year', $this->year)
                ->has('holidays', $expected)
                ->where('holidays.0.permissions.can_update', false)
                ->where('holidays.0.permissions.can_delete', false)
                ->missing('canManage'));
    }
});

it('reads another year from ?year= and falls back to this year on nonsense', function (): void {
    Holiday::factory()->create(['date' => '2031-03-26', 'name' => 'Test Day']);

    $this->actingAs($this->yaseen)
        ->get('/holidays?year=2031')
        ->assertInertia(fn (Assert $page) => $page
            ->where('year', 2031)
            ->has('holidays', 1)
            ->where('holidays.0.name', 'Test Day'));

    $this->actingAs($this->yaseen)
        ->get('/holidays?year=90210')
        ->assertInertia(fn (Assert $page) => $page->where('year', $this->year));
});

it('sends an Admin to the screen that can edit the calendar, keeping the year', function (): void {
    $this->actingAs($this->admin)->get('/holidays')->assertRedirect('/admin/holidays');
    $this->actingAs($this->admin)->get('/holidays?year=2027')->assertRedirect('/admin/holidays?year=2027');
});

it('has no write route: a write to /holidays is not found for anybody', function (): void {
    foreach ([$this->yaseen, $this->accountant] as $user) {
        $this->actingAs($user)->post('/holidays', ['date' => '2031-01-01', 'name' => 'Nope'])->assertStatus(405);
    }

    expect(Holiday::where('name', 'Nope')->exists())->toBeFalse();
});

it('sends a guest to sign in', function (): void {
    $this->get('/holidays')->assertRedirect('/login');
});
