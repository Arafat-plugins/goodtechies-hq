<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Concerns\BuildsActivityDay;
use App\Http\Controllers\Concerns\BuildsTimerState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Time\DeleteActivityRequest;
use App\Models\TimeEntry;
use App\Services\ActivityDeletionService;
use App\Services\ScreenshotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Employee → Time → My activity: one day of the person's own timer sessions, minute by minute,
 * and the website domains the time was spent on. Remote timer users only, the same gate as the
 * Time page (`TimeEntryPolicy::viewAny`).
 */
class ActivityController extends Controller
{
    use BuildsActivityDay;
    use BuildsTimerState;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', TimeEntry::class);

        $employee = $request->user()?->employee;

        abort_if($employee === null, 403);

        $employee->loadMissing('user:id,name');

        return Inertia::render('Employee/Time/Activity', [
            'activity' => $this->activityDay($employee, $this->activityDate($request)),
            'screenshots' => app(ScreenshotService::class)->forDay($request->user(), $employee, $this->activityDate($request)),
            'timer' => $this->timerState($request, $employee),
        ]);
    }

    /** Delete one program or website from one of my days. My work time stays (decision 13-13). */
    public function destroy(DeleteActivityRequest $request, ActivityDeletionService $deletions): RedirectResponse
    {
        $seconds = $deletions->delete(
            $request->user()->employee,
            $request->day(),
            $request->string('kind')->toString(),
            $request->string('name')->toString(),
            $request->user(),
        );

        return $seconds === null
            ? back()->with('error', 'That is not in this day any more.')
            : back()->with('success', 'Deleted. Your work time is unchanged.');
    }
}
