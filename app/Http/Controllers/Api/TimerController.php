<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\EarlyFinishReasonRequired;
use App\Exceptions\TimerStateException;
use App\Http\Controllers\Concerns\BuildsTimerState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Extension\AddTimeRequest;
use App\Http\Requests\Extension\PauseEntryRequest;
use App\Http\Requests\Extension\TimerEntryRequest;
use App\Http\Requests\Time\StartTimerRequest;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Services\TimerService;
use App\Services\WorkDayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The timer extension's state and its four verbs (docs/extension-api.md §2).
 *
 * New entry points into the same `TimerService` the web timer uses (flow F3), answering the
 * shared `timerState()` block on every success and the §3 envelope on every refusal.
 */
class TimerController extends Controller
{
    use BuildsTimerState;

    public function __construct(
        private readonly TimerService $timer,
        private readonly WorkDayService $workDay,
    ) {}

    public function state(Request $request): JsonResponse
    {
        return response()->json($this->timerState($request, $this->employee($request)));
    }

    public function tasks(Request $request): JsonResponse
    {
        return response()->json(['tasks' => $this->timeableTasks($request)]);
    }

    /**
     * One week of the caller's OWN counted hours, per day and per project — the Windows timer
     * app's "Tracker hours" chart (December 2026, the modern tracker window).
     *
     * Monday to Sunday; `?offset=-1` is last week, clamped to the past year and never the future.
     * The same rule as `today.counted_seconds` (stopped, approved, somebody's hours), so the
     * chart and the ring above it never disagree. Scoped by `employee_id` from the token, so
     * nobody else's hours can be asked for: there is no parameter that names a person.
     */
    public function week(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $offset = max(-52, min(0, (int) $request->query('offset', 0)));
        $start = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeeks($offset);
        $end = $start->copy()->addDays(6);

        $rows = TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->stopped()
            ->counted()
            ->groupBy('work_date', 'project_id')
            ->selectRaw('work_date, project_id, sum(duration_seconds) as seconds')
            ->toBase()
            ->get();

        $names = Project::query()
            ->whereIn('id', $rows->pluck('project_id')->filter()->unique()->values())
            ->pluck('name', 'id');
        $name = fn ($id): ?string => $id === null ? null : ($names[$id] ?? null);

        $totals = [];
        foreach ($rows as $row) {
            $key = (string) $name($row->project_id);
            $totals[$key] = ($totals[$key] ?? 0) + (int) $row->seconds;
        }
        arsort($totals);
        $order = array_keys($totals);

        $days = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $date = $day->toDateString();
            $perProject = [];
            foreach ($rows as $row) {
                if (substr((string) $row->work_date, 0, 10) === $date) {
                    $key = (string) $name($row->project_id);
                    $perProject[$key] = ($perProject[$key] ?? 0) + (int) $row->seconds;
                }
            }
            $projects = [];
            foreach ($order as $key) {
                if (isset($perProject[$key])) {
                    $projects[] = ['name' => $key === '' ? null : $key, 'seconds' => $perProject[$key]];
                }
            }
            $days[] = ['date' => $date, 'seconds' => array_sum($perProject), 'projects' => $projects];
        }

        return response()->json(['week' => [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'offset' => $offset,
            'total_seconds' => array_sum($totals),
            'target_seconds_per_day' => $this->timer->targetSecondsFor($employee),
            'days' => $days,
            'projects' => array_map(fn (string $key): array => ['name' => $key === '' ? null : $key, 'seconds' => $totals[$key]], $order),
        ]]);
    }

    /**
     * "Start work" (no task: general work) or ▶ on a task (decision 13-03).
     *
     * With nothing open this starts the person's day — and first asks `WorkDayService` whether a
     * reason is owed for an early finish (422 `early_reason_required` until it comes). With the
     * main timer already going it SWITCHES what the time is going to: another task, or back to
     * general work with no task. The hours never stop counting across a switch.
     */
    public function start(StartTimerRequest $request): JsonResponse
    {
        $employee = $this->employee($request);

        $task = $request->taskId() === null ? null : Task::query()
            ->visibleTo($request->user())
            ->notArchived()
            ->whereKey($request->taskId())
            ->firstOrFail();

        try {
            $current = $this->timer->current($employee);

            if ($current === null) {
                $this->workDay->assertMayStart($employee, $request->earlyReason());

                $entry = $this->timer->start(
                    $employee,
                    $task,
                    $request->clientUuid(),
                    $request->startedAt(),
                    countsTowardHours: true,
                );
            } else {
                $entry = $this->timer->switchTo($employee, $task, $request->clientUuid());
            }
        } catch (EarlyFinishReasonRequired $e) {
            return response()->json([...$e->body(), 'state' => $this->timerState($request, $employee)], 422);
        } catch (TimerStateException $e) {
            return $this->conflict($request, $employee, $e);
        }

        $entry->forceFill(['activity_source' => 'extension'])->save();

        return response()->json($this->timerState($request, $employee));
    }

    /** A break, with why (decision 13-03). */
    public function pause(PauseEntryRequest $request): JsonResponse
    {
        return $this->onEntry($request, fn (TimeEntry $entry) => $this->timer->pause($entry, null, $request->breakReason(), $request->breakNote()));
    }

    public function resume(TimerEntryRequest $request): JsonResponse
    {
        return $this->onEntry($request, fn (TimeEntry $entry) => $this->timer->resume($entry));
    }

    public function stop(TimerEntryRequest $request): JsonResponse
    {
        return $this->onEntry($request, fn (TimeEntry $entry) => $this->timer->stop($entry));
    }

    /**
     * Time worked with the timer off (decision 13-05): written as waiting, and in no total until
     * an Admin accepts it on the Time page's queue. Time already recorded is refused, so an
     * approval can never count an hour twice.
     */
    public function addTime(AddTimeRequest $request): JsonResponse
    {
        $employee = $this->employee($request);

        $task = $request->taskId() === null ? null : Task::query()
            ->visibleTo($request->user())
            ->notArchived()
            ->whereKey($request->taskId())
            ->firstOrFail();

        $overlap = $this->timer->overlapping($employee, $request->startedAt(), $request->endedAt());

        if ($overlap !== null) {
            return response()->json([
                'error' => 'time_overlaps',
                'message' => 'You already have time from '.$overlap->started_at->format('g:i a').' to '
                    .($overlap->ended_at?->format('g:i a') ?? 'now').'. Choose a time outside it.',
            ], 422);
        }

        try {
            $this->timer->manualEntry($employee, $task, $request->startedAt(), $request->endedAt(), $request->reason(), $request->user(), alwaysApprove: true);
        } catch (TimerStateException $e) {
            return response()->json(['error' => 'time_refused', 'message' => $e->getMessage()], 422);
        }

        return response()->json($this->timerState($request, $employee), 201);
    }

    private function onEntry(TimerEntryRequest $request, callable $action): JsonResponse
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

        try {
            $action($entry);
        } catch (TimerStateException $e) {
            return $this->conflict($request, $employee, $e);
        }

        return response()->json($this->timerState($request, $employee));
    }

    private function conflict(Request $request, Employee $employee, TimerStateException $e): JsonResponse
    {
        $code = $e->getMessage() === TimerStateException::notPaused()->getMessage()
            ? 'entry_not_paused'
            : 'entry_not_running';

        return response()->json([
            'error' => $code,
            'message' => $e->getMessage(),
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
