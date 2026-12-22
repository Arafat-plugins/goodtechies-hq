<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Http\Resources\HolidayResource;
use App\Models\Holiday;
use App\Services\HolidayService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The company holiday calendar, read-only, for everybody who is not an Admin (December 2026
 * issue list, phase 1: *"employee ra holidays tab dekhte partesena … employee er jonno open kore
 * dao"*).
 *
 * A holiday is the same fact for the whole company (`HolidayPolicy::viewAny` is any active
 * user), so there is nothing to hide and nothing to scope. Writing stays on the Admin's screen
 * at `/admin/holidays` (`can:settings.manage`); this route has no write verb at all, and an
 * Admin who lands here is sent to their own screen, where the Add / Edit / Remove controls are.
 */
class HolidayController extends Controller
{
    public function __construct(private readonly HolidayService $holidays) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', Holiday::class);

        $year = $this->year($request);

        if (Gate::forUser($request->user())->allows('create', Holiday::class)) {
            return redirect()->route('admin.holidays.index', $request->has('year') ? ['year' => $year] : []);
        }

        return Inertia::render('Shared/Holidays', [
            'year' => $year,
            'years' => $this->holidays->years(),
            'currentYear' => $this->holidays->currentYear(),
            'holidays' => HolidayResource::collection($this->holidays->year($year))->resolve($request),
        ]);
    }

    /** `?year=`, bounded the way the Admin screen bounds it; anything else is this year. */
    private function year(Request $request): int
    {
        $year = (int) $request->query('year', (string) $this->holidays->currentYear());

        return $year >= 2000 && $year <= 2100 ? $year : $this->holidays->currentYear();
    }
}
