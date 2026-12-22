<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\BuildsTimerState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Extension\HeartbeatRequest;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Services\ActivityService;
use App\Services\IdleRule;
use App\Services\TimerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The extension's heartbeat: a batch of activity minutes for one running entry
 * (docs/extension-api.md §5). Stored idempotently, then the server's idle rule is asked.
 */
class HeartbeatController extends Controller
{
    use BuildsTimerState;

    public function __construct(
        private readonly TimerService $timer,
        private readonly ActivityService $activity,
        private readonly IdleRule $idle,
    ) {}

    public function __invoke(HeartbeatRequest $request): JsonResponse
    {
        $employee = $this->employee($request);

        $entry = TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereKey($request->timeEntryId())
            ->first();

        if ($entry === null) {
            return response()->json([
                'error' => 'entry_not_found',
                'message' => 'That timer session was not found.',
            ], 404);
        }

        // December 2026 issue list, phase 2: the extension is alive whatever its batch says, so a
        // closed goodERP tab must not stop this employee's timer (`TimerService::stopLeft`).
        $this->timer->markExtensionAlive($employee);

        // December 2026 issue list, phase 4: the Windows timer app uses this same endpoint.
        $desktop = $request->client() === 'desktop';

        if ($desktop) {
            $this->timer->markDesktopAlive($employee);
        }

        $minutes = array_map(
            fn (array $sample): Carbon => Carbon::parse((string) $sample['minute']),
            $request->samples(),
        );

        if (! $entry->isRunning()) {
            // Stopped by the server for silence or a closed tab, and the extension proves it
            // kept recording through it: the session carries on and the minutes count.
            if (! $this->timer->resumeAfterSilence($entry, $minutes)) {
                return $this->notRunning($request, $employee);
            }
        } elseif ($this->timer->stopIfSilentBefore($entry, $minutes)) {
            // The batch starts after a silence longer than the timeout (the computer slept, or
            // Chrome was closed): the entry ends at its last check-in, as the sweep would have.
            return $this->notRunning($request, $employee);
        }

        $this->timer->heartbeat($entry, $this->timer->checkInFor($minutes));

        $result = $this->activity->storeSamples(
            $entry,
            $request->samples(),
            $desktop ? ActivityService::SOURCE_DESKTOP : ActivityService::SOURCE_EXTENSION,
        );

        $this->idle->apply($entry->fresh(), Carbon::now());

        return response()->json($this->timerState($request, $employee) + $result);
    }

    private function notRunning(Request $request, Employee $employee): JsonResponse
    {
        return response()->json([
            'error' => 'entry_not_running',
            'message' => 'This timer is not running any more.',
            'state' => $this->timerState($request, $employee),
        ], 409);
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        abort_if($employee === null, 403);

        return $employee;
    }
}
