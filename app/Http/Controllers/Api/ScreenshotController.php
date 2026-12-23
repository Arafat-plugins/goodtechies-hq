<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\BuildsTimerState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Extension\StoreScreenshotRequest;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Services\ScreenshotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Windows timer app's screenshots (docs/extension-api.md §10, decision 13-11).
 */
class ScreenshotController extends Controller
{
    use BuildsTimerState;

    public function __construct(private readonly ScreenshotService $screenshots) {}

    /** "I have read that screenshots are taken", from the computer it is about. */
    public function notice(Request $request): JsonResponse
    {
        $device = $this->screenshots->deviceOf($request->user());

        if ($device === null) {
            return $this->refuse($request, 'device_not_found', 'This computer is not connected.', 404);
        }

        $this->screenshots->noticeSeen($device);

        return response()->json($this->timerState($request, $this->employee($request)));
    }

    public function store(StoreScreenshotRequest $request): JsonResponse
    {
        $entry = TimeEntry::query()
            ->where('employee_id', $this->employee($request)->getKey())
            ->whereKey($request->integer('time_entry_id'))
            ->first();

        if ($entry === null) {
            return $this->refuse($request, 'entry_not_found', 'That timer session was not found.', 404);
        }

        if (! $this->screenshots->enabled()) {
            return $this->refuse($request, 'screenshots_off', 'Screenshots are turned off.', 409);
        }

        if ($this->screenshots->deviceOf($request->user())?->screenshots_notice_at === null) {
            return $this->refuse($request, 'notice_not_seen', 'The screenshot notice has not been confirmed on this computer.', 409);
        }

        // Paused (a break) and stopped (End day) alike: nothing is kept.
        if (! $entry->isRunning()) {
            return $this->refuse($request, 'entry_not_running', 'This timer is not running any more.', 409);
        }

        $kept = $this->screenshots->store($entry, $request->file('image')) !== null;

        return response()->json(['kept' => $kept], $kept ? 201 : 200);
    }

    private function refuse(Request $request, string $error, string $message, int $status): JsonResponse
    {
        $state = $status === 409 ? ['state' => $this->timerState($request, $this->employee($request))] : [];

        return response()->json(['error' => $error, 'message' => $message] + $state, $status);
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        abort_if($employee === null, 403);

        return $employee;
    }
}
