<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\TimeEntryResource;
use App\Models\ActivitySample;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TimeEntryBreak;
use App\Services\ScreenshotService;
use App\Services\SettingsService;
use App\Services\TimerService;
use App\Services\WorkDayService;
use App\Support\BreakReason;
use App\Support\TimerFlag;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The one shape "what is my timer doing" is answered in.
 *
 * It is built here and sent from three places — the Time page's props, the persistent bar's
 * `GET /employee/time/current`, and the reply to every start / pause / resume / stop. One
 * builder, so the bar and the page cannot hold different ideas of whether a timer is running;
 * the same discipline `BuildsDiscussionPayload` keeps for a thread.
 *
 * **It is also the reconciliation channel.** The client's `localStorage` is a cache of intent;
 * this is the truth. Whenever a response carries this block the widget throws away its own idea
 * of the session and takes this one — which is how a browser learns that the watchdog stopped
 * its timer at 13:04 while it was asleep.
 *
 * `server_time` rides along for the same reason: the counter ticks against the SERVER's clock
 * plus the seconds since the payload arrived, so a laptop whose clock is twenty minutes out does
 * not display twenty minutes of work nobody did.
 */
trait BuildsTimerState
{
    /**
     * @return array<string, mixed>
     */
    private function timerState(Request $request, Employee $employee): array
    {
        $timer = app(TimerService::class);
        $settings = app(SettingsService::class);

        $running = $timer->current($employee);
        $today = Carbon::today();

        $lastSample = $running === null
            ? null
            : ActivitySample::query()
                ->where('time_entry_id', $running->getKey())
                ->orderByDesc('minute_at')
                ->first(['minute_at', 'source']);

        return [
            'server_time' => Carbon::now()->toIso8601String(),

            'running' => $running === null
                ? null
                : (new TimeEntryResource($running))->resolve($request),

            // December 2026 issue list, phase 2: with nothing running, how the last session of
            // the past twelve hours ended — so the extension and the dashboard can SAY why a timer
            // stopped instead of it just being off. `reason` is the entry's flag sentence, or null
            // when the person stopped it themselves. Absent while something is running.
            'last_stop' => $running === null ? $this->lastStop($employee) : null,

            // Decision 13-03 — the main timer. `break`: the open break while paused, and why.
            // `break_reasons`: the choices every client offers (one list, kept here).
            // `early_finish`: with nothing running, the short day a reason is owed for, so a
            // client can ask BEFORE "Start work" instead of after a refusal.
            'break' => $this->openBreak($timer, $running),
            'break_reasons' => BreakReason::choices(),
            'early_finish' => $running === null ? app(WorkDayService::class)->earlyFinishOwed($employee) : null,

            'today' => [
                'date' => $today->toDateString(),
                // Banked, finished and approved. The running entry is NOT in here — the widget
                // adds its own live elapsed on top, so the number never claims a session has a
                // length it does not have yet.
                'counted_seconds' => $timer->countedSecondsOn($employee, $today),
                // Finished but unsigned. Shown beside the total in words, never folded into it.
                'pending_seconds' => $timer->pendingSecondsOn($employee, $today),
                'target_seconds' => $timer->targetSecondsFor($employee),
                // Finished, counted time per task today — the "how long on each task" the main
                // timer keeps (decision 13-03). General work is the row with `task_id` null. The
                // running entry is not in here, for the reason given above.
                'by_task' => $this->todayByTask($employee, $today),
                // Decision 13-05: finished breaks today, the system's idle pauses left out. The
                // break going on now is `break.started_at`, which the client counts itself.
                'break_seconds' => $this->breakSecondsOn($employee, $today),
            ],

            // Time added by hand on any day that an Admin has not decided yet (decision 13-05).
            'waiting_seconds' => (int) TimeEntry::query()->where('employee_id', $employee->getKey())->awaitingDecision()->sum('duration_seconds'),

            // The client pings once a minute (Part D §7). Sent rather than hard-coded in Vue so
            // the cadence and the rule that punishes missing it come from the same place.
            'heartbeat_seconds' => 60,
            // What happens if it stops pinging, in the widget's own words. An employee who is
            // told "your timer stops after 5 minutes offline" is not surprised by a flag.
            'heartbeat_timeout_minutes' => (int) $settings->get('heartbeat_timeout_minutes'),
            'manual_time_requires_approval' => (bool) $settings->get('manual_time_requires_approval'),

            // Phase 11 (docs/extension-api.md §4): what the extension's idle prompt needs, and
            // whether the server has already auto-paused the running entry.
            'activity' => [
                'idle_prompt_seconds' => (int) $settings->get('idle_prompt_seconds'),
                'idle_pause_minutes' => (int) $settings->get('idle_pause_minutes'),
                'meeting_default_minutes' => 60,
                'pending_idle' => $running?->idle_pending_from === null ? null : [
                    'idle_from' => $running->idle_pending_from->toIso8601String(),
                    'auto_paused_at' => $running->idle_auto_paused_at?->toIso8601String(),
                ],
                'last_sample_minute' => $lastSample?->minute_at?->toIso8601String(),
                'last_sample_source' => $lastSample?->source,
                // December 2026 issue list, phase 4: the Windows timer app is running for this person,
                // so the extension leaves the idle prompt to it.
                'desktop_alive' => $timer->desktopAlive($employee),
            ],

            // Decision 13-11: whether the Windows app takes screenshots, and whether the person
            // has confirmed the notice on this computer.
            'screenshots' => app(ScreenshotService::class)->stateFor($request->user()),
        ];
    }

    /**
     * The tasks this person may time against: the ones assigned to them that are still open.
     *
     * `Task::visibleTo()` is the scope, so the picker can only ever offer what the endpoint
     * would accept — and a task they are not assigned to is absent here for exactly the reason
     * it answers 404 there.
     *
     * @return list<array{id: int, title: string, project: string|null}>
     */
    /**
     * @return array{reason: string|null, label: string, note: string|null, started_at: string}|null
     */
    private function openBreak(TimerService $timer, ?TimeEntry $running): ?array
    {
        $break = $running === null ? null : $timer->openBreak($running);

        if ($break === null) {
            return null;
        }

        $reason = $break->reason === null ? null : BreakReason::tryFrom($break->reason);

        return [
            'reason' => $reason?->value,
            'label' => $reason?->label() ?? 'Break',
            'note' => $break->note,
            'started_at' => $break->started_at->toIso8601String(),
        ];
    }

    private function breakSecondsOn(Employee $employee, Carbon $today): int
    {
        return (int) TimeEntryBreak::query()
            ->where('employee_id', $employee->getKey())
            ->whereBetween('started_at', [$today->copy()->startOfDay(), $today->copy()->endOfDay()])
            ->whereNotNull('ended_at')
            ->where(fn ($query) => $query->whereNull('reason')->orWhere('reason', '!=', BreakReason::Auto->value))
            ->get(['started_at', 'ended_at'])
            ->sum(fn (TimeEntryBreak $break): int => (int) $break->started_at->diffInSeconds($break->ended_at));
    }

    /**
     * @return list<array{task_id: int|null, title: string|null, project: string|null, seconds: int}>
     */
    private function todayByTask(Employee $employee, Carbon $today): array
    {
        $rows = TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $today->toDateString())
            ->stopped()
            ->counted()
            ->groupBy('task_id')
            ->selectRaw('task_id, sum(duration_seconds) as seconds')
            ->toBase()
            ->get();

        $tasks = Task::query()
            ->whereIn('id', $rows->pluck('task_id')->filter()->values())
            ->with('project:id,name')
            ->get(['id', 'title', 'project_id'])
            ->keyBy('id');

        return $rows
            ->map(fn ($row): array => [
                'task_id' => $row->task_id === null ? null : (int) $row->task_id,
                'title' => $row->task_id === null ? null : $tasks->get($row->task_id)?->title,
                'project' => $row->task_id === null ? null : $tasks->get($row->task_id)?->project?->name,
                'seconds' => (int) $row->seconds,
            ])
            ->sortByDesc('seconds')
            ->values()
            ->all();
    }

    /**
     * @return array{entry_id: int, task: string|null, ended_at: string, reason: string|null, by_server: bool}|null
     */
    private function lastStop(Employee $employee): ?array
    {
        $entry = TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereNotNull('ended_at')
            ->where('ended_at', '>=', Carbon::now()->subHours(12))
            ->with('task:id,title')
            ->orderByDesc('ended_at')
            ->first();

        if ($entry === null) {
            return null;
        }

        return [
            'entry_id' => (int) $entry->getKey(),
            'task' => $entry->task?->title,
            'ended_at' => $entry->ended_at->toIso8601String(),
            'reason' => $entry->flag_reason,
            'by_server' => TimerFlag::isServerStop($entry->flag_reason),
        ];
    }

    private function timeableTasks(Request $request): array
    {
        return Task::query()
            ->visibleTo($request->user())
            ->notArchived()
            ->open()
            ->with('project:id,name')
            ->orderBy('title')
            ->limit(200)
            ->get(['id', 'title', 'project_id'])
            ->map(fn (Task $task): array => [
                'id' => (int) $task->id,
                'title' => (string) $task->title,
                'project' => $task->project?->name,
            ])
            ->values()
            ->all();
    }

    /**
     * Resolve an entry the requester is allowed to know exists.
     *
     * Through `visibleTo()` and `firstOrFail()`, so another employee's entry is **404** and not
     * 403 — a 403 would confirm the record is there, which Part C §1 forbids. Whether they may
     * CHANGE the one they can see is the policy's question, asked separately by the caller.
     */
    private function visibleEntry(Request $request, TimeEntry $entry): TimeEntry
    {
        return TimeEntry::query()
            ->visibleTo($request->user())
            ->with(['task:id,title,project_id', 'project:id,name'])
            ->whereKey($entry->getKey())
            ->firstOrFail();
    }
}
