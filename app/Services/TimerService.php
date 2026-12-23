<?php

namespace App\Services;

use App\Events\TaskChanged;
use App\Exceptions\TimerStateException;
use App\Models\Employee;
use App\Models\IdleDecision;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\TimeEntryBreak;
use App\Models\User;
use App\Support\AuditEvent;
use App\Support\BreakReason;
use App\Support\IdleDecisionKind;
use App\Support\TimeEntryType;
use App\Support\TimerFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The remote timer (master prompt Part D §7, Phase 4).
 *
 * Every rule about a `time_entries` row lives here. The controllers resolve a record, check a
 * policy and call one method; the watchdog command calls two. There is no second place a timer
 * is started, paused or stopped, which is the same discipline `TaskService::transition()` keeps
 * for a status (decision 2-9).
 *
 * ## The three facts this service is built around
 *
 * **1. One open entry per employee is the database's promise, not this file's.** Every method
 * that could create a second one is wrapped in a catch for
 * `time_entries_one_open_per_employee`, the partial unique index. The `if` above the catch
 * exists to produce a readable sentence in the ordinary case; the index exists because the
 * widget, a replayed offline batch and the watchdog can all reach the same employee in the same
 * millisecond and an `if` cannot settle that (decision 3-1).
 *
 * **2. `client_uuid` is the idempotency key, and nothing here ever increments.** Every write
 * sets `ended_at`, `duration_seconds` and `paused_seconds` to absolute values computed from
 * timestamps. Replaying the same batch five times therefore produces the same row five times
 * over — there is no `+=` for a retry to double.
 *
 * **3. The server wins.** A client that was offline for six hours is believed exactly as far as
 * its heartbeats go and not one second further, and an entry the watchdog has already stopped
 * keeps the watchdog's ending unless the replayed heartbeats prove a later one. See `replay()`.
 *
 * ## Thresholds
 *
 * `heartbeat_timeout_minutes`, `timer_max_session_hours` and `manual_time_requires_approval` are
 * read from `SettingsService` on every call. There is no constant for any of them here: an Admin
 * who changes one in Settings has changed the rule, and a value copied into this file is a rule
 * that quietly ignores them.
 */
class TimerService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly TaskService $tasks,
    ) {}

    /* ============================================================== reading the state */

    /**
     * This employee's open entry — running or paused — if they have one.
     */
    public function current(Employee $employee): ?TimeEntry
    {
        return TimeEntry::query()
            ->with(['task:id,title,project_id', 'project:id,name'])
            ->where('employee_id', $employee->getKey())
            ->open()
            ->first();
    }

    /**
     * Seconds already banked on `$date`: finished entries that count (see `scopeCounted`).
     *
     * The open entry is deliberately not in here. Its duration is a question about `now()`, so
     * the widget adds its own live elapsed on top rather than the server pretending a running
     * session has a fixed length.
     */
    public function countedSecondsOn(Employee $employee, ?Carbon $date = null): int
    {
        return (int) TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', ($date ?? Carbon::today())->toDateString())
            ->stopped()
            ->counted()
            ->sum('duration_seconds');
    }

    /**
     * Seconds on `$date` that are finished but waiting for somebody to sign them off.
     *
     * Reported separately and never folded into the total, because a manual entry that has not
     * been approved has not been agreed — but hiding it entirely is how an employee concludes
     * the system lost their afternoon.
     */
    public function pendingSecondsOn(Employee $employee, ?Carbon $date = null): int
    {
        return (int) TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', ($date ?? Carbon::today())->toDateString())
            ->stopped()
            ->whereNull('approved_at')
            ->sum('duration_seconds');
    }

    /**
     * The employee's daily target in seconds — `schedules.working_hours_per_day`, which for Tapu
     * is 5 h. Null when they have no schedule, in which case the widget shows a total and no bar
     * rather than counting against a number nobody set.
     */
    public function targetSecondsFor(Employee $employee): ?int
    {
        $hours = $employee->schedule?->working_hours_per_day;

        if ($hours === null) {
            return null;
        }

        return (int) round(((float) $hours) * 3600);
    }

    /* ==================================================================== the verbs */

    /**
     * Start tracking `$task` — or, with no task, GENERAL WORK: the remote main timer running with
     * no task chosen (decision 13-03). Only a row that counts toward hours may have no task; an
     * office task-timer breakdown is a split of a clocked day BY task, so it always names one.
     *
     * Idempotent on `$clientUuid`: a widget that sent the start, lost the connection before the
     * reply and sent it again gets back the entry it already made, not a second one.
     */
    public function start(
        Employee $employee,
        ?Task $task,
        string $clientUuid,
        ?Carbon $at = null,
        bool $countsTowardHours = true,
    ): TimeEntry {
        if ($task === null && ! $countsTowardHours) {
            throw new \InvalidArgumentException('A task-timer breakdown entry needs a task.');
        }

        $existing = $this->byClientUuid($clientUuid);

        if ($existing !== null) {
            // Only this employee's own retry lands on the row it made — the rule `replay()`
            // applies. Another person's uuid is not a key into their timer: the call is an
            // ordinary new start under a uuid of the server's own, so it can neither hand back
            // their entry nor be "recovered" onto it by the unique index below.
            if ((int) $existing->employee_id === (int) $employee->getKey()) {
                return $existing;
            }

            $clientUuid = (string) Str::uuid();
        }

        // The readable refusal. The index below is what actually guarantees it.
        if ($this->current($employee) !== null) {
            throw TimerStateException::alreadyOpen();
        }

        $startedAt = $this->notInTheFuture($at ?? Carbon::now());

        $entry = $this->createOrRecover($clientUuid, fn (): TimeEntry => TimeEntry::create([
            'employee_id' => $employee->getKey(),
            'task_id' => $task?->getKey(),
            'project_id' => $task?->project_id,
            'work_date' => $this->workDate($startedAt),
            'started_at' => $startedAt,
            'entry_type' => TimeEntryType::Auto,
            'client_uuid' => $clientUuid,
            // The first heartbeat is the start itself: otherwise an entry whose tab is closed
            // in its first minute would have nothing for rule 1 to measure from.
            'last_heartbeat_at' => $startedAt,
            // False for an office/Admin task timer: a breakdown of a clocked day, never hours
            // (decision 12-73). The remote timer's own start leaves it at true.
            'counts_toward_hours' => $countsTowardHours,
        ]));

        if ($entry->wasRecentlyCreated) {
            $this->announce($entry, everyViewer: false);
        }

        return $entry;
    }

    /**
     * ▶ on a task card (flow F3): make `$task` the one this employee is timing.
     *
     * - Nothing open: an ordinary `start()`.
     * - Already open on THIS task: running stays running; paused resumes. Pressing ▶ twice is
     *   not two sessions.
     * - Open on ANOTHER task: that one is stopped here and now, then this one starts. One open
     *   entry per person is still the index's promise — the stop and the start are one
     *   transaction, so a failed start leaves the old session running rather than lost.
     *
     * Idempotent on `$clientUuid` the way `start()` is: a retried press that already landed
     * gets its own entry back rather than switching away from it.
     */
    public function switchTo(Employee $employee, ?Task $task, string $clientUuid, bool $countsTowardHours = true): TimeEntry
    {
        $existing = $this->byClientUuid($clientUuid);

        if ($existing !== null && (int) $existing->employee_id === (int) $employee->getKey()) {
            return $existing;
        }

        return DB::transaction(function () use ($employee, $task, $clientUuid, $countsTowardHours): TimeEntry {
            $current = $this->current($employee);

            // The same task — or general work to general work (decision 13-03).
            $same = $task === null ? $current?->task_id === null : (int) $current?->task_id === (int) $task->getKey();

            if ($current !== null && $same) {
                return $current->isPaused() ? $this->resume($current) : $current;
            }

            if ($current !== null) {
                $this->stop($current);
            }

            return $this->start($employee, $task, $clientUuid, null, $countsTowardHours);
        });
    }

    /**
     * Stop this employee's open task-timer BREAKDOWN entry, if there is one — the office clock's
     * clock-out calls this (flow F3: an office/Admin entry cannot outlive the clock-in it
     * belongs to). A remote entry is never touched here: that timer is its own day.
     */
    public function stopBreakdownFor(Employee $employee, ?Carbon $at = null): ?TimeEntry
    {
        $entry = $this->current($employee);

        if ($entry === null || $entry->countsTowardHours()) {
            return null;
        }

        return $this->stop($entry, $at);
    }

    /**
     * Pause a running entry. The pause's own clock starts here and is banked on resume or stop.
     *
     * Every pause is a BREAK with a reason (decision 13-03): `$reason` is what the person picked,
     * or `Auto` when the system paused an idle timer — and null only when an older client paused
     * without saying.
     */
    public function pause(TimeEntry $entry, ?Carbon $at = null, ?BreakReason $reason = null, ?string $note = null): TimeEntry
    {
        $this->assertOpen($entry);

        if (! $entry->isRunning()) {
            throw TimerStateException::notRunning();
        }

        $at = $this->notBefore($this->notInTheFuture($at ?? Carbon::now()), $entry->started_at);

        $entry->forceFill([
            'paused_at' => $at,
            'last_heartbeat_at' => $this->latest($entry->last_heartbeat_at, $at),
        ])->save();
        TimeEntryBreak::query()->create([
            'time_entry_id' => $entry->getKey(),
            'employee_id' => $entry->employee_id,
            'started_at' => $at,
            'reason' => $reason?->value,
            'note' => $reason === BreakReason::Other && $note !== null ? mb_substr(trim($note), 0, 200) : null,
        ]);
        app(ActivityService::class)->rollup($entry);

        $this->announce($entry, everyViewer: false);

        return $entry;
    }

    /**
     * Resume a paused entry, banking the pause that just ended.
     */
    public function resume(TimeEntry $entry, ?Carbon $at = null): TimeEntry
    {
        $this->assertOpen($entry);

        if (! $entry->isPaused()) {
            throw TimerStateException::notPaused();
        }

        $at = $this->notBefore($this->notInTheFuture($at ?? Carbon::now()), $entry->paused_at);

        $entry->forceFill([
            'paused_seconds' => (int) $entry->paused_seconds + (int) $entry->paused_at->diffInSeconds($at),
            'paused_at' => null,
            'last_heartbeat_at' => $this->latest($entry->last_heartbeat_at, $at),
            'idle_pending_from' => null,
            'idle_auto_paused_at' => null,
        ])->save();
        $this->endBreak($entry, $at);

        $this->announce($entry, everyViewer: false);

        return $entry;
    }

    /**
     * The open break of `$entry`, if it is on one — what the clients show ("On a break: Lunch").
     */
    public function openBreak(TimeEntry $entry): ?TimeEntryBreak
    {
        return $entry->isPaused()
            ? TimeEntryBreak::query()->where('time_entry_id', $entry->getKey())->whereNull('ended_at')->first()
            : null;
    }

    /**
     * Close the entry's open break at `$at`. A break that would have begun after `$at` (a stop
     * written back to a last heartbeat before the pause) never happened, so it is removed —
     * the same rule `stop()` applies to the pause's seconds.
     */
    private function endBreak(TimeEntry $entry, Carbon $at): void
    {
        $open = TimeEntryBreak::query()->where('time_entry_id', $entry->getKey())->whereNull('ended_at')->first();

        if ($open === null) {
            return;
        }

        if ($open->started_at->greaterThan($at)) {
            $open->delete();

            return;
        }

        $open->forceFill(['ended_at' => $at])->save();
    }

    /**
     * Stop an open entry at `$at`, optionally flagging it with a reason.
     *
     * This is the one place a duration is written. `$at` may be in the past — that is exactly
     * what watchdog rule 1 does when it ends an entry at its last heartbeat — so a pause that
     * had not begun by `$at` is discarded rather than counted.
     */
    public function stop(TimeEntry $entry, ?Carbon $at = null, ?string $flagReason = null): TimeEntry
    {
        $this->assertOpen($entry);

        $endedAt = $this->notBefore($this->notInTheFuture($at ?? Carbon::now()), $entry->started_at);

        // Rule 1 applied at the moment of the stop (brief 028). A RUNNING entry whose browser
        // went quiet for longer than the timeout ends at its last heartbeat, not at whatever
        // moment somebody finally pressed ⏹, clocked out or ▶'d another task — the same ending
        // the watchdog would have written had it run. Without this, a clock-out the morning after
        // a PC was switched off banks the whole night. A paused entry is left alone: time after
        // its pause never counts, so its end point cannot add any.
        if ($entry->paused_at === null && $this->isAbandonedAt($entry, $endedAt)) {
            $endedAt = $this->lastSignOfLife($entry);
            $flagReason ??= TimerFlag::heartbeatTimeout($this->heartbeatTimeoutMinutes(), $endedAt->format('g:i a'));
        }

        $pausedSeconds = (int) $entry->paused_seconds;

        if ($entry->paused_at !== null && $entry->paused_at->lessThanOrEqualTo($endedAt)) {
            // A pause that started before the stop point ends at the stop point. One that would
            // have started after it never happened as far as this entry is concerned.
            $pausedSeconds += (int) $entry->paused_at->diffInSeconds($endedAt);
        }

        $entry->forceFill([
            ...$this->closure($entry->started_at, $endedAt, $pausedSeconds),
            // An entry the timer measured is approved by the system the moment it stops. Only a
            // hand-written or hand-corrected one has to be signed off.
            'approved_at' => $entry->approved_at ?? Carbon::now(),
            'idle_pending_from' => null,
            'idle_auto_paused_at' => null,
        ])->save();
        $this->endBreak($entry, $endedAt);
        app(ActivityService::class)->rollup($entry);

        if ($flagReason !== null) {
            $this->flag($entry, $flagReason);
        }

        $this->refreshTaskTotal((int) $entry->task_id);

        // Every viewer, not only the watchers: the task's total moved, and that number is on
        // every card that shows the task.
        $this->announce($entry, everyViewer: true);

        return $entry;
    }

    /**
     * Record that the running client is still there.
     *
     * Monotonic: a heartbeat that arrives out of order, or one a replayed batch carries from
     * before the last live ping, never moves `last_heartbeat_at` backwards — which would hand
     * rule 1 an entry to kill that is perfectly alive.
     */
    public function heartbeat(TimeEntry $entry, ?Carbon $at = null): TimeEntry
    {
        $this->assertOpen($entry);

        $at = $this->notInTheFuture($at ?? Carbon::now());

        $entry->forceFill([
            'last_heartbeat_at' => $this->latest($entry->last_heartbeat_at, $at),
        ])->save();

        // A beat after a "tab closed" mark means a page is still alive — a reload, or another
        // tab — so the mark is void and the sweep must not stop this entry for it.
        $mark = $this->leavingMark((int) $entry->employee_id);

        if ($mark !== null && $at->greaterThanOrEqualTo($mark)) {
            Cache::forget(self::leavingKey((int) $entry->employee_id));
        }

        return $entry;
    }

    /* ============================================================== the tab-close beacon */

    /** Seconds a "tab closed" mark waits before the sweep acts on it — a reload's grace. */
    public const LEAVING_GRACE_SECONDS = 30;

    public static function leavingKey(int $employeeId): string
    {
        return "timer-leaving:{$employeeId}";
    }

    /**
     * The browser said its last goodERP tab is going (`pagehide` beacon). Only a mark: the sweep
     * stops the open entry AT this moment once the mark is `LEAVING_GRACE_SECONDS` old and no
     * heartbeat has arrived since — a reloaded page beats straight away and cancels it.
     */
    public function markLeaving(Employee $employee, ?Carbon $at = null): void
    {
        Cache::put(self::leavingKey((int) $employee->getKey()), ($at ?? Carbon::now())->toIso8601String(), 600);
    }

    private function leavingMark(int $employeeId): ?Carbon
    {
        $raw = Cache::get(self::leavingKey($employeeId));

        return is_string($raw) ? Carbon::parse($raw)->setTimezone(config('app.timezone')) : null;
    }

    /**
     * Stop every open entry (task timer and remote timer alike) whose employee closed the last
     * tab at least `LEAVING_GRACE_SECONDS` ago with no sign of life since, at the closing time.
     *
     * @return list<int> the ids stopped
     */
    public function stopLeft(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();

        $employeeIds = TimeEntry::query()->open()->distinct()->pluck('employee_id')
            ->map(fn ($id): int => (int) $id)->all();

        if ($employeeIds === []) {
            return [];
        }

        $marks = Cache::many(array_map(fn (int $id): string => self::leavingKey($id), $employeeIds));
        $stopped = [];

        foreach ($employeeIds as $employeeId) {
            $raw = $marks[self::leavingKey($employeeId)] ?? null;

            if (! is_string($raw)) {
                continue;
            }

            $mark = Carbon::parse($raw)->setTimezone(config('app.timezone'));

            if ($mark->copy()->addSeconds(self::LEAVING_GRACE_SECONDS)->greaterThan($now)) {
                continue;
            }

            // December 2026 issue list, phase 2: the timer extension is a client of its own. While
            // it is still checking in, closing the last goodERP TAB is not the end of the session
            // — the extension's next heartbeat (≤ 60 s) cancels the mark. Without this the mark
            // won the race about half the time, because the grace is 30 s and the extension beats
            // once a minute. If the extension has gone quiet too, the mark stands and stops it.
            if ($this->extensionAlive($employeeId, $now)) {
                continue;
            }

            $entry = TimeEntry::query()->open()->where('employee_id', $employeeId)->first();

            // Started, or beaten, after the tab closed: another page is alive. The mark is spent.
            if ($entry !== null
                && $entry->started_at->lessThanOrEqualTo($mark)
                && ($entry->last_heartbeat_at === null || $entry->last_heartbeat_at->lessThanOrEqualTo($mark))) {
                $this->stop($entry, $mark, TimerFlag::tabClosed($mark->format('g:i a')));
                $stopped[] = (int) $entry->getKey();
            }

            Cache::forget(self::leavingKey($employeeId));
        }

        return $stopped;
    }

    /* ======================================================= the extension's own liveness */

    /** How long after its last heartbeat the timer extension still counts as alive. */
    public const EXTENSION_ALIVE_SECONDS = 150;

    public static function extensionAliveKey(int $employeeId): string
    {
        return "timer-extension-alive:{$employeeId}";
    }

    /** The paired extension just checked in for this employee (`Api/HeartbeatController`). */
    public function markExtensionAlive(Employee $employee, ?Carbon $at = null): void
    {
        Cache::put(
            self::extensionAliveKey((int) $employee->getKey()),
            ($at ?? Carbon::now())->toIso8601String(),
            self::EXTENSION_ALIVE_SECONDS,
        );
    }

    public static function desktopAliveKey(int $employeeId): string
    {
        return "timer-desktop-alive:{$employeeId}";
    }

    /**
     * The Windows timer app just checked in (December 2026 issue list, phase 4). While it is alive
     * the state says so (`activity.desktop_alive`), and the Chrome extension leaves the idle prompt
     * to it, so the person is asked once and not twice.
     */
    public function markDesktopAlive(Employee $employee, ?Carbon $at = null): void
    {
        Cache::put(
            self::desktopAliveKey((int) $employee->getKey()),
            ($at ?? Carbon::now())->toIso8601String(),
            self::EXTENSION_ALIVE_SECONDS,
        );
    }

    public function desktopAlive(Employee $employee, ?Carbon $now = null): bool
    {
        $raw = Cache::get(self::desktopAliveKey((int) $employee->getKey()));

        return is_string($raw)
            && Carbon::parse($raw)->addSeconds(self::EXTENSION_ALIVE_SECONDS)->greaterThan($now ?? Carbon::now());
    }

    private function extensionAlive(int $employeeId, Carbon $now): bool
    {
        $raw = Cache::get(self::extensionAliveKey($employeeId));

        if (! is_string($raw)) {
            return false;
        }

        return Carbon::parse($raw)->addSeconds(self::EXTENSION_ALIVE_SECONDS)->greaterThan($now);
    }

    /**
     * December 2026 issue list, phase 2 (*"remote user er extension timer naki majhe majhe off
     * hoye jay"*): undo a stop the SERVER made only because it stopped hearing from the
     * extension, when the extension reconnects with minutes that prove it kept recording.
     *
     * The extension queues one sample per minute while it believes the timer runs, offline
     * included, and sends the queue when the network is back. Until now the server had already
     * stopped the entry at its last check-in (rule 1, or the closed-tab rule), answered 409, and
     * the extension threw the queue away — so a power cut or a dropped connection both stopped
     * the timer AND lost the minutes worked through it.
     *
     * The entry is re-opened only when ALL of these hold — otherwise the stop stands:
     * - it was stopped by the server for silence or a closed tab (`TimerFlag::isServerStop`),
     *   never by the person;
     * - the employee has no other open entry and has started none since;
     * - the batch's minutes form a chain: the first is within the silence timeout of the stop,
     *   and no two consecutive minutes are further apart than the timeout. A laptop that SLEPT
     *   leaves a hole longer than that, and a hole is not work.
     *
     * Re-opened, the entry runs again with its check-in at the end of the last proven minute;
     * the caller stores the samples and checks it in as usual. The flag goes, because the stop
     * it described did not stand.
     *
     * @param  list<Carbon>  $minutes  the batch's sample minutes (start of each minute)
     */
    public function resumeAfterSilence(TimeEntry $entry, array $minutes): bool
    {
        if (! $entry->isStopped() || ! TimerFlag::isServerStop($entry->flag_reason) || $minutes === []) {
            return false;
        }

        $timeout = $this->heartbeatTimeoutMinutes() * 60;

        $minutes = array_map(fn (Carbon $m): Carbon => $this->notInTheFuture($m), $minutes);
        usort($minutes, fn (Carbon $a, Carbon $b): int => $a <=> $b);

        // The chain must start where the server lost the entry: no later than the timeout after
        // its end, and not entirely before it (that would be minutes it already has).
        $first = $minutes[0];
        $last = $minutes[count($minutes) - 1]->copy()->addMinute();

        if ($first->greaterThan($entry->ended_at->copy()->addSeconds($timeout)) || $last->lessThanOrEqualTo($entry->ended_at)) {
            return false;
        }

        for ($i = 1, $n = count($minutes); $i < $n; $i++) {
            if ($minutes[$i - 1]->diffInSeconds($minutes[$i]) > $timeout) {
                return false;
            }
        }

        return DB::transaction(function () use ($entry, $last): bool {
            $fresh = TimeEntry::query()->whereKey($entry->getKey())->lockForUpdate()->first();

            if ($fresh === null || ! $fresh->isStopped() || ! TimerFlag::isServerStop($fresh->flag_reason)) {
                return false;
            }

            $employeeId = (int) $fresh->employee_id;

            $newer = TimeEntry::query()
                ->where('employee_id', $employeeId)
                ->whereKeyNot($fresh->getKey())
                ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('started_at', '>', $fresh->started_at))
                ->exists();

            if ($newer) {
                return false;
            }

            $fresh->forceFill([
                'ended_at' => null,
                'paused_at' => null,
                'duration_seconds' => null,
                'approved_at' => null,
                'flagged_at' => null,
                'flag_reason' => null,
                'last_heartbeat_at' => $this->notInTheFuture($last),
            ])->save();

            $entry->setRawAttributes($fresh->getAttributes(), true);

            $this->refreshTaskTotal((int) $fresh->task_id);
            $this->announce($fresh, everyViewer: true);

            return true;
        });
    }

    /**
     * December 2026 issue list, phase 2: the extension's batch, held against the entry's last
     * check-in. When the first minute of the batch comes LATER than the silence timeout after
     * the last check-in, the computer was asleep or Chrome was closed in between — the same
     * silence rule 1 would have stopped the entry for had the sweep run in time. So the entry
     * ends at its last check-in, flagged, exactly as the sweep would have ended it, instead of
     * the hole being counted as work.
     *
     * @param  list<Carbon>  $minutes
     */
    public function stopIfSilentBefore(TimeEntry $entry, array $minutes): bool
    {
        if (! $entry->isRunning() || $minutes === []) {
            return false;
        }

        $first = min(array_map(fn (Carbon $m): Carbon => $this->notInTheFuture($m), $minutes));

        if (! $this->isAbandonedAt($entry, $first)) {
            return false;
        }

        $at = $this->lastSignOfLife($entry);

        $this->stop($entry, $at, TimerFlag::heartbeatTimeout($this->heartbeatTimeoutMinutes(), $at->format('g:i a')));

        return true;
    }

    /**
     * When an extension batch proves the client was alive: now, for a live tick (its minute
     * ended within the last two minutes); otherwise the end of the batch's last minute. A live tick's minute ends about now; a backlog sent after an outage
     * ends where the backlog ends, so the check-in does not claim the outage itself.
     *
     * @param  list<Carbon>  $minutes
     */
    public function checkInFor(array $minutes): Carbon
    {
        $now = Carbon::now();

        if ($minutes === []) {
            return $now;
        }

        $end = max(array_map(fn (Carbon $m): Carbon => $this->notInTheFuture($m), $minutes))->copy()->addMinute();

        // A live tick's minute ended moments ago: that is now. Anything older is a backlog.
        return $end->greaterThanOrEqualTo($now->copy()->subMinutes(2)) ? $now : $end;
    }

    /* ================================================================= offline replay */

    /**
     * Replay what a browser did while it could not reach the server.
     *
     * The batch carries the `client_uuid` the widget generated before the session started, the
     * task, the start, the heartbeats it buffered, the pause it accumulated and — if the session
     * ended offline — the stop it believes in.
     *
     * **Only the heartbeats are evidence.** Everything the batch claims is measured against
     * `max(heartbeats ∪ {started_at})`, and the entry never ends later than that. A laptop that
     * was shut at 13:04 and reopened at 19:00 replays a stop at 19:00 and a last heartbeat at
     * 13:04, and the entry ends at 13:04 with a sentence on it saying why.
     *
     * **Nothing here increments.** Every value written is absolute, so the same batch replayed
     * any number of times lands the same row in the same state. That is what makes the endpoint
     * safe to retry, and it is asserted directly in the tests.
     *
     * @param  list<string>  $heartbeats  ISO timestamps, in any order
     */
    public function replay(
        Employee $employee,
        Task $task,
        string $clientUuid,
        Carbon $startedAt,
        array $heartbeats = [],
        int $pausedSeconds = 0,
        ?Carbon $stoppedAt = null,
    ): TimeEntry {
        $startedAt = $this->notInTheFuture($startedAt);

        // What the client can actually prove. Its own start counts — it reached the server or it
        // did not, and either way the session demonstrably began.
        $evidence = $this->evidence($startedAt, $heartbeats);

        $entry = $this->byClientUuid($clientUuid);

        if ($entry === null) {
            return $this->replayIntoNewEntry(
                $employee, $task, $clientUuid, $startedAt, $evidence, $pausedSeconds, $stoppedAt,
            );
        }

        // Somebody else's uuid is not a key into this employee's timer. Hand back nothing to
        // work with rather than letting a replay touch another person's afternoon.
        if ((int) $entry->employee_id !== (int) $employee->getKey()) {
            throw TimerStateException::alreadyOpen();
        }

        return $entry->isStopped()
            ? $this->replayIntoStoppedEntry($entry, $evidence, $pausedSeconds)
            : $this->replayIntoOpenEntry($entry, $evidence, $pausedSeconds, $stoppedAt);
    }

    /**
     * The batch describes a session the server never heard of.
     */
    private function replayIntoNewEntry(
        Employee $employee,
        Task $task,
        string $clientUuid,
        Carbon $startedAt,
        Carbon $evidence,
        int $pausedSeconds,
        ?Carbon $stoppedAt,
    ): TimeEntry {
        // A session the client says is still going may only stay open if the employee has no
        // other open entry — the one-open rule is not suspended because a laptop was shut. When
        // it must close, it is INSERTED closed rather than opened and then stopped: an open row
        // would collide with the very index this branch exists to respect.
        $mustClose = $stoppedAt !== null || $this->current($employee) !== null;

        $attributes = [
            'employee_id' => $employee->getKey(),
            'task_id' => $task->getKey(),
            'project_id' => $task->project_id,
            'work_date' => $this->workDate($startedAt),
            'started_at' => $startedAt,
            'entry_type' => TimeEntryType::Auto,
            'client_uuid' => $clientUuid,
            'last_heartbeat_at' => $evidence,
            'paused_seconds' => max(0, $pausedSeconds),
        ];

        if ($mustClose) {
            $attributes = [
                ...$attributes,
                ...$this->closure($startedAt, $evidence, max(0, $pausedSeconds)),
                'approved_at' => Carbon::now(),
            ];
        }

        $entry = $this->createOrRecover(
            $clientUuid,
            fn (): TimeEntry => TimeEntry::create($attributes),
        );

        // `createOrRecover` may have handed back a row another request had already written, in
        // which case this batch is a replay after all and the branches above own it.
        if (! $entry->wasRecentlyCreated) {
            return $entry->isStopped()
                ? $this->replayIntoStoppedEntry($entry, $evidence, $pausedSeconds)
                : $this->replayIntoOpenEntry($entry, $evidence, $pausedSeconds, $stoppedAt);
        }

        if ($mustClose) {
            $this->refreshTaskTotal((int) $task->getKey());

            $trimmed = $this->trimReason($stoppedAt, $evidence);

            if ($trimmed !== null) {
                $this->flag($entry, $trimmed);
            }
        }

        return $entry;
    }

    /**
     * The server has already closed this entry — the watchdog did, or the employee stopped it
     * from another tab.
     *
     * The server's ending stands unless the replayed heartbeats prove a later one, which is the
     * spec's "extends the entry only up to the replayed heartbeats". A client that thinks it ran
     * until six o'clock and can show a heartbeat at ten past one gets ten past one.
     */
    private function replayIntoStoppedEntry(TimeEntry $entry, Carbon $evidence, int $pausedSeconds): TimeEntry
    {
        if ($evidence->lessThanOrEqualTo($entry->ended_at)) {
            // Nothing new was proved. Idempotent by construction: this is where the second and
            // third replay of the same batch land.
            return $entry;
        }

        $wasFlagged = $entry->isFlagged();

        $entry->forceFill($this->closure(
            $entry->started_at,
            $evidence,
            max((int) $entry->paused_seconds, max(0, $pausedSeconds)),
        ))->save();

        // The flag survives the extension, but its sentence must not: the old one named the
        // moment the entry used to end, and that is no longer where it ends. A flag whose reason
        // has stopped being true is worse than none.
        if ($wasFlagged) {
            $this->flag($entry, TimerFlag::extendedOnReplay($evidence->format('g:i a')), $entry->flagged_at);
        }

        $this->refreshTaskTotal((int) $entry->task_id);

        return $entry;
    }

    /**
     * The entry is still open here. Bring its heartbeat and pause up to date, and close it if
     * the client says the session ended.
     */
    private function replayIntoOpenEntry(
        TimeEntry $entry,
        Carbon $evidence,
        int $pausedSeconds,
        ?Carbon $stoppedAt,
    ): TimeEntry {
        $entry->forceFill([
            'last_heartbeat_at' => $this->latest($entry->last_heartbeat_at, $evidence),
            // The client knows about pauses the server never heard; the server knows about ones
            // this batch predates. Neither may shrink the other.
            'paused_seconds' => max((int) $entry->paused_seconds, max(0, $pausedSeconds)),
        ])->save();

        if ($stoppedAt !== null) {
            $this->stop($entry, $evidence, $this->trimReason($stoppedAt, $evidence));
        }

        return $entry;
    }

    /**
     * A sentence when the client claimed meaningfully more than it could prove, and null when it
     * did not. The minute of slack is for a browser clock that is a little fast, not for six
     * hours of a closed laptop.
     */
    private function trimReason(?Carbon $stoppedAt, Carbon $evidence): ?string
    {
        if ($stoppedAt === null || $stoppedAt->lessThanOrEqualTo($evidence->copy()->addMinute())) {
            return null;
        }

        return TimerFlag::replayTrimmed($evidence->format('g:i a'));
    }

    /**
     * The latest moment the client can actually vouch for.
     *
     * @param  list<string>  $heartbeats
     */
    private function evidence(Carbon $startedAt, array $heartbeats): Carbon
    {
        $latest = $startedAt->copy();

        foreach ($heartbeats as $heartbeat) {
            try {
                $at = Carbon::parse($heartbeat);
            } catch (\Throwable) {
                // A malformed timestamp is not evidence. It is also not a reason to reject the
                // rest of a batch somebody's afternoon depends on.
                continue;
            }

            $at = $this->notInTheFuture($at);

            if ($at->greaterThan($latest)) {
                $latest = $at;
            }
        }

        return $latest;
    }

    /* ================================================== manual entries and corrections */

    /**
     * A stretch typed in afterwards: "I worked 09:00–11:30 on this and forgot to start it."
     *
     * Always carries a reason — the Form Request requires one — and counts toward totals only
     * when `settings.manual_time_requires_approval` is off. When it is on the row is written
     * with `approved_at` null and is reported as awaiting approval rather than hidden.
     *
     * No task is general work (decision 13-05). `$alwaysApprove` is the Windows app's "Add time":
     * the client asked that it counts only once an Admin accepts it, whatever the setting says.
     */
    public function manualEntry(
        Employee $employee,
        ?Task $task,
        Carbon $startedAt,
        Carbon $endedAt,
        string $reason,
        User $actor,
        bool $alwaysApprove = false,
    ): TimeEntry {
        $this->assertSaneRange($startedAt, $endedAt);

        $requiresApproval = $alwaysApprove || (bool) $this->settings->get('manual_time_requires_approval');

        $entry = TimeEntry::create([
            'employee_id' => $employee->getKey(),
            'task_id' => $task?->getKey(),
            'project_id' => $task?->project_id,
            'work_date' => $this->workDate($startedAt),
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'duration_seconds' => (int) $startedAt->diffInSeconds($endedAt),
            'entry_type' => TimeEntryType::Manual,
            // Server-generated, so every row has exactly one idempotency key and no code path
            // downstream has to reason about a null one.
            'client_uuid' => (string) Str::uuid(),
            'reason' => $reason,
            'approved_at' => $requiresApproval ? null : Carbon::now(),
            'approved_by' => $requiresApproval ? null : $actor->getKey(),
        ]);

        $this->refreshTaskTotal((int) $task?->getKey());

        return $entry;
    }

    /**
     * This person's own time that `$startedAt`–`$endedAt` would count twice: finished, running or
     * waiting for approval. Refused rows are not time, and an office breakdown is a split of it.
     */
    public function overlapping(Employee $employee, Carbon $startedAt, Carbon $endedAt): ?TimeEntry
    {
        return TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('counts_toward_hours', true)
            ->whereNull('rejected_at')
            ->where('started_at', '<', $endedAt)
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $startedAt))
            ->orderBy('started_at')
            ->first();
    }

    /**
     * Correct an entry's start and finish, with a reason, and write the change to `audit_logs`.
     *
     * Every edit is recorded old-value-to-new, whoever made it — the employee fixing a timer
     * they forgot to stop, or an Admin correcting somebody else's day. The plan names the Admin
     * case; logging only that one would mean the trail depended on who was signed in, which is
     * not a trail.
     *
     * An edited entry re-enters approval when `manual_time_requires_approval` is on. That is
     * Part D §21's rule for "forgot to stop the timer" read literally: a corrected figure is a
     * claimed figure, and the setting is what decides whether a claim counts unsigned.
     */
    public function edit(
        TimeEntry $entry,
        Carbon $startedAt,
        Carbon $endedAt,
        string $reason,
        User $actor,
    ): TimeEntry {
        $this->assertSaneRange($startedAt, $endedAt);

        // `rejection_reason` is in here because an edit CLEARS one (see the write below). A
        // refusal that disappeared from the row with nothing in the log saying it ever existed
        // would be a hole in exactly the trail this event was added for.
        $old = [
            'started_at' => $entry->started_at?->toIso8601String(),
            'ended_at' => $entry->ended_at?->toIso8601String(),
            'duration_seconds' => $entry->duration_seconds,
            'reason' => $entry->reason,
            'rejection_reason' => $entry->rejection_reason,
            'counts' => $entry->counts(),
        ];

        $requiresApproval = (bool) $this->settings->get('manual_time_requires_approval');

        // A correction states the whole range, so the pause the original session had is already
        // inside the number the person typed. Keeping the old `paused_seconds` on top would
        // subtract it twice.
        $entry->forceFill([
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'work_date' => $this->workDate($startedAt),
            'paused_at' => null,
            'paused_seconds' => 0,
            'duration_seconds' => (int) $startedAt->diffInSeconds($endedAt),
            'reason' => $reason,
            'edited_at' => Carbon::now(),
            'edited_by' => $actor->getKey(),
            'approved_at' => $requiresApproval ? null : ($entry->approved_at ?? Carbon::now()),
            'approved_by' => $requiresApproval ? null : $entry->approved_by,
            // A correction answers a refusal. The figure somebody turned down is not the figure
            // on the row any more, so the refusal — and its sentence, which was about the old
            // hours — goes with it and the entry re-enters the queue on its new numbers. Leaving
            // it would also break `time_entries_not_approved_and_rejected` whenever the setting
            // is off and the edit approves the row on the spot.
            'rejected_at' => null,
            'rejected_by' => null,
            'rejection_reason' => null,
        ])->save();

        $new = [
            'started_at' => $entry->started_at?->toIso8601String(),
            'ended_at' => $entry->ended_at?->toIso8601String(),
            'duration_seconds' => $entry->duration_seconds,
            'reason' => $entry->reason,
            'rejection_reason' => $entry->rejection_reason,
            'counts' => $entry->counts(),
        ];

        $this->audit->record(AuditEvent::TimeEntryEdited, $entry, $old, $new, $actor);

        $this->refreshTaskTotal((int) $entry->task_id);

        return $entry;
    }

    /**
     * Take the work between two moments off a person's own timer sessions, and say how many
     * seconds that was (decision 13-11: a deleted screenshot takes its 20 minutes with it).
     *
     * Only time that counted is taken: breaks and idle time already discarded are left out. It
     * becomes a pause, as discarded idle time does, so the session keeps its start and end.
     */
    public function removeStretch(Employee $employee, Carbon $from, Carbon $to): int
    {
        return DB::transaction(function () use ($employee, $from, $to): int {
            $total = 0;

            $entries = TimeEntry::query()
                ->where('employee_id', $employee->getKey())
                ->where('entry_type', TimeEntryType::Auto)
                ->where('counts_toward_hours', true)
                ->where('started_at', '<', $to)
                ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $from))
                ->with(['breaks', 'idleDecisions'])
                ->lockForUpdate()
                ->get();

            foreach ($entries as $entry) {
                $start = max($entry->started_at->getTimestamp(), $from->getTimestamp());
                $end = min(($entry->ended_at ?? $entry->paused_at ?? Carbon::now())->getTimestamp(), $to->getTimestamp());

                $away = $entry->breaks
                    ->map(fn (TimeEntryBreak $break): array => [$break->started_at->getTimestamp(), $break->ended_at?->getTimestamp() ?? $end])
                    ->concat($entry->idleDecisions
                        ->filter(fn (IdleDecision $idle): bool => $idle->decision === IdleDecisionKind::Discard && $idle->idle_to !== null)
                        ->map(fn (IdleDecision $idle): array => [$idle->idle_from->getTimestamp(), $idle->idle_to->getTimestamp()]))
                    ->sortBy(0);

                $seconds = 0;
                $at = $start;

                foreach ($away as [$awayFrom, $awayTo]) {
                    $seconds += max(0, min($awayFrom, $end) - $at);
                    $at = max($at, $awayTo);
                }

                $seconds = min($seconds + max(0, $end - $at), $entry->elapsedSeconds());

                if ($seconds <= 0) {
                    continue;
                }

                $entry->forceFill([
                    'paused_seconds' => (int) $entry->paused_seconds + $seconds,
                    'discarded_seconds' => (int) $entry->discarded_seconds + $seconds,
                    ...($entry->isStopped() ? ['duration_seconds' => (int) $entry->duration_seconds - $seconds] : []),
                ])->save();

                $this->refreshTaskTotal((int) $entry->task_id);
                $this->announce($entry, everyViewer: true);

                $total += $seconds;
            }

            return $total;
        });
    }

    /* ============================================ Admin → Workforce → Time: the read model */

    /**
     * The approval queue: every finished entry nobody has ruled on, oldest first.
     *
     * **Oldest first, and that is the whole of the ordering.** A queue sorted by size, by who
     * recorded it or by how far over a target it puts somebody would be a ranking of people,
     * which Part H forbids outright — and it would also be the wrong queue: the entry that has
     * been waiting longest is the one holding up somebody's record. Date, then id, so two
     * entries from the same day come back in the order they were made and the list does not
     * reshuffle between page loads.
     *
     * Scoped by `TimeEntry::visibleTo()`, like every other count on the screen. Bounded, because
     * a queue is something you clear: if it ever runs past the limit the screen says so rather
     * than paginating a backlog nobody is reading to the end of.
     *
     * @return Collection<int, TimeEntry>
     */
    public function awaitingDecision(User $viewer, int $limit): Collection
    {
        return TimeEntry::query()
            ->visibleTo($viewer)
            ->awaitingDecision()
            ->with(['employee.user:id,name', 'task:id,title,project_id', 'project:id,name', 'editor:id,name'])
            ->orderBy('work_date')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * How many are waiting in total — the number the bounded list above may have cut off.
     */
    public function awaitingDecisionCount(User $viewer): int
    {
        return TimeEntry::query()->visibleTo($viewer)->awaitingDecision()->count();
    }

    /**
     * Entries the watchdog flagged that **already count**, newest first.
     *
     * A separate list from the queue, and deliberately so. An entry the timer stopped at a lost
     * heartbeat is approved by the system at stop (see `stop()`), so it is in somebody's total
     * already and is not waiting for anybody — but it carries a sentence saying the hours may
     * not be right, and a screen that only showed what was *waiting* would never surface it. It
     * gets a Reject and no Approve: there is nothing to approve, only hours to take back out.
     *
     * @return Collection<int, TimeEntry>
     */
    public function flaggedAndCounted(User $viewer, Carbon $from, Carbon $to, int $limit): Collection
    {
        return TimeEntry::query()
            ->visibleTo($viewer)
            ->flagged()
            ->counted()
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->with(['employee.user:id,name', 'task:id,title,project_id', 'project:id,name'])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * What has been ruled on lately, newest decision first.
     *
     * The screen needs it for one reason: **a refusal is not a deletion**, and the person who
     * made it has to be able to see what they turned down and why, rather than watching a row
     * disappear and having to take it on trust. It is also how an Admin undoes a mistake — a
     * refused entry can be approved from here.
     *
     * @return Collection<int, TimeEntry>
     */
    public function recentlyDecided(User $viewer, int $limit): Collection
    {
        return TimeEntry::query()
            ->visibleTo($viewer)
            ->stopped()
            ->where(fn (Builder $query) => $query->whereNotNull('rejected_at')->orWhereNotNull('approved_by'))
            ->with(['employee.user:id,name', 'task:id,title,project_id', 'project:id,name', 'approver:id,name', 'rejector:id,name'])
            ->orderByRaw('greatest(coalesce(approved_at, \'-infinity\'::timestamptz), coalesce(rejected_at, \'-infinity\'::timestamptz)) desc')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Counted and pending seconds per group, for one day and for the week that contains it.
     *
     * The plan's "hours today/week by employee/project/task" is this method called three times
     * with a different column. Two queries per call and not one, so that **"counts" and "is
     * waiting" stay `scopeCounted()` and `scopeAwaitingDecision()`** rather than being respelled
     * as raw SQL here — decision 2-37 applied to the predicate this whole phase turns on. Only
     * the today/week split is conditional arithmetic, and a date is not a predicate anybody else
     * states.
     *
     * Pending is reported beside the total and never inside it (decision 4-7): hours nobody has
     * signed off are not hours, but an employee whose afternoon is simply missing from the
     * Admin's screen has no way to find out that it is waiting.
     *
     * @return array<int, array{today: int, week: int, pending_week: int}>
     */
    public function secondsByGroup(User $viewer, string $column, Carbon $from, Carbon $to, Carbon $today): array
    {
        $base = fn (): Builder => TimeEntry::query()
            ->visibleTo($viewer)
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull($column)
            ->groupBy($column);

        $totals = [];

        $counted = $base()
            ->stopped()
            ->counted()
            ->selectRaw(
                "{$column} as group_id, "
                .'sum(case when work_date = ? then duration_seconds else 0 end) as today_seconds, '
                .'sum(duration_seconds) as week_seconds',
                [$today->toDateString()],
            )
            ->get();

        foreach ($counted as $row) {
            $totals[(int) $row->group_id] = [
                'today' => (int) $row->today_seconds,
                'week' => (int) $row->week_seconds,
                'pending_week' => 0,
            ];
        }

        $pending = $base()
            ->awaitingDecision()
            ->selectRaw("{$column} as group_id, sum(duration_seconds) as pending_seconds")
            ->get();

        foreach ($pending as $row) {
            $id = (int) $row->group_id;

            $totals[$id] ??= ['today' => 0, 'week' => 0, 'pending_week' => 0];
            $totals[$id]['pending_week'] = (int) $row->pending_seconds;
        }

        return $totals;
    }

    /* ================================================================== the approval queue */

    /**
     * Sign an entry off: from here on these hours count.
     *
     * One write and one predicate. `approved_at` is set, and every total in the application
     * starts including this entry the moment it is — decision 4-7's whole point is that nothing
     * else had to be told. `tasks.tracked_seconds` is recomputed for the same reason (4-8): it
     * is a cache of exactly this query.
     *
     * A previously REFUSED entry is approved by clearing the refusal, not by layering an
     * approval on top of it. The CHECK constraint `time_entries_not_approved_and_rejected`
     * makes that mandatory rather than a habit — an entry that both counted and had been turned
     * down is the contradiction the constraint exists to prevent. The refusal's reason goes into
     * the audit row's old value on the way out, so changing one's mind is not how a refusal gets
     * erased from the record.
     *
     * Idempotent on an entry that already counts: no second write and no second audit row, so a
     * double-clicked button does not produce two sign-offs of the same afternoon.
     */
    public function approve(TimeEntry $entry, User $actor, ?Carbon $at = null): TimeEntry
    {
        $this->assertDecidable($entry);

        if ($entry->counts()) {
            return $entry;
        }

        $old = $entry->approvalAuditValues();

        $entry->forceFill([
            'approved_at' => $this->notInTheFuture($at ?? Carbon::now()),
            'approved_by' => $actor->getKey(),
            // Clearing all three together: a row that kept the refusal's author and sentence
            // beside a live approval would read as refused on any screen that asked the wrong
            // one of the two questions.
            'rejected_at' => null,
            'rejected_by' => null,
            'rejection_reason' => null,
        ])->save();

        $this->audit->record(
            AuditEvent::TimeEntryApproved,
            $entry,
            $old,
            $entry->approvalAuditValues(),
            $actor,
        );

        $this->refreshTaskTotal((int) $entry->task_id);

        return $entry;
    }

    /**
     * Refuse an entry, with the reason kept on the row.
     *
     * **Rejecting is not deleting.** The row stays exactly where it was, the hours stay on it,
     * and the employee's Time page still shows the afternoon they recorded — with the sentence
     * saying why it does not count. The alternative, deleting it, loses the only evidence of
     * what was claimed, and an afternoon that simply vanishes is one the employee reports as
     * lost time a fortnight later with nothing to point at.
     *
     * It does not count because `approved_at` is null, which is what it was before anybody
     * ruled. No total learned a new word; `rejected_at` only records that the waiting is over
     * (decision 4-7).
     *
     * An entry that already COUNTS can be refused — that is an Admin taking hours back out of a
     * total, which is precisely what they open this screen to be able to do — and
     * `refreshTaskTotal()` therefore runs on this path too.
     */
    public function reject(TimeEntry $entry, string $reason, User $actor, ?Carbon $at = null): TimeEntry
    {
        $this->assertDecidable($entry);

        $old = $entry->approvalAuditValues();

        $entry->forceFill([
            'approved_at' => null,
            'approved_by' => null,
            'rejected_at' => $this->notInTheFuture($at ?? Carbon::now()),
            'rejected_by' => $actor->getKey(),
            'rejection_reason' => $reason,
        ])->save();

        $this->audit->record(
            AuditEvent::TimeEntryRejected,
            $entry,
            $old,
            $entry->approvalAuditValues(),
            $actor,
        );

        $this->refreshTaskTotal((int) $entry->task_id);

        return $entry;
    }

    /**
     * A decision can only be made about a finished entry.
     *
     * A session still going has no agreed length to approve — the number would keep moving after
     * the sign-off — which is the same reason `TimeEntryPolicy::update()` refuses to correct an
     * open entry. The policy refuses it first; this is the rule stated where every caller passes,
     * so a command or a seeder cannot route around it.
     */
    private function assertDecidable(TimeEntry $entry): void
    {
        if (! $entry->isStopped()) {
            throw TimerStateException::stillRunning();
        }
    }

    /* ==================================================================== the watchdog */

    /**
     * Rule 1 — no heartbeat for `settings.heartbeat_timeout_minutes`: stop the entry AT its last
     * heartbeat and flag it.
     *
     * "A closed laptop never logs hours" is the whole requirement, and the ending has to be the
     * last heartbeat rather than now, or the laptop logs every hour it was shut.
     *
     * It sweeps paused entries as well as running ones. A paused session banks no time either
     * way, but an open row holds the employee's one timer slot — leave it and Tapu cannot start
     * tomorrow's.
     *
     * @return list<int> the ids stopped
     */
    public function stopAbandoned(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $timeout = $this->heartbeatTimeoutMinutes();
        $deadline = $now->copy()->subMinutes($timeout);

        $stale = TimeEntry::query()
            ->open()
            // An entry that has not pinged since it started is measured from its start, so a
            // session begun ten seconds ago is not swept for having no heartbeat yet.
            ->whereRaw('coalesce(last_heartbeat_at, started_at) <= ?', [$deadline])
            ->orderBy('id')
            ->get();

        $stopped = [];

        foreach ($stale as $entry) {
            $endAt = $entry->last_heartbeat_at ?? $entry->started_at;

            $this->stop($entry, $endAt, TimerFlag::heartbeatTimeout($timeout, $endAt->format('g:i a')));

            $stopped[] = (int) $entry->getKey();
        }

        return $stopped;
    }

    /**
     * Both rules, in the watchdog's order, behind ONE cheap `exists` — what the request sweep
     * runs (`TimerSweep`, brief 028). Nearly every minute nothing is stale or overlong, and then
     * this costs that one statement; only when something is does it pay for the two sweeps.
     *
     * @return array{stopped: list<int>, paused: list<int>}
     */
    public function sweep(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();

        // A closed last tab first: it ends the entry at the closing moment,
        // which is earlier than anything the two rules below would write.
        $left = $this->stopLeft($now);

        $staleBefore = $now->copy()->subMinutes($this->heartbeatTimeoutMinutes());
        $maxHours = (float) $this->settings->get('timer_max_session_hours');

        $due = TimeEntry::query()
            ->open()
            ->where(function (Builder $query) use ($staleBefore, $maxHours, $now): void {
                $query->whereRaw('coalesce(last_heartbeat_at, started_at) <= ?', [$staleBefore]);

                if ($maxHours > 0) {
                    $query->orWhere(fn (Builder $overlong) => $overlong
                        ->whereNull('paused_at')
                        ->whereNull('flagged_at')
                        ->where('started_at', '<=', $now->copy()->subSeconds((int) round($maxHours * 3600))));
                }
            })
            ->exists();

        if (! $due) {
            return ['stopped' => $left, 'paused' => []];
        }

        return [
            'stopped' => [...$left, ...$this->stopAbandoned($now)],
            'paused' => $this->pauseOverlongSessions($now),
        ];
    }

    /**
     * Brief 028 — the one-off repair for what rule 1 should have done and did not, because no
     * scheduler was running: a task-timer BREAKDOWN row (`counts_toward_hours = false`, decision
     * 12-73) that was closed more than the heartbeat timeout after its last heartbeat — by a
     * clock-out, a ⏹ or a ▶ elsewhere, the next morning — is re-ended at that heartbeat.
     *
     * - **Breakdown rows only.** A counting row is somebody's hours and pay; it is never
     *   rewritten here (a counting row is a correction through `edit()`, with its audit trail).
     * - **Timer rows only**: an `auto` entry nobody has hand-corrected (`edited_at` null). A
     *   manual entry has no heartbeats to be measured against.
     * - **The duration never grows**: it becomes the smaller of what was stored and the wall
     *   clock up to the heartbeat. Only the pause TOTAL is stored, not when each pause fell, so
     *   that is the one figure that is certainly not past the last heartbeat.
     * - **Idempotent**: a repaired row ends at its heartbeat, so it no longer matches.
     *
     * @return list<int> the ids repaired
     */
    public function repairOverruns(): array
    {
        $timeout = $this->heartbeatTimeoutMinutes();

        $overruns = TimeEntry::query()
            ->stopped()
            ->where('counts_toward_hours', false)
            ->where('entry_type', TimeEntryType::Auto->value)
            ->whereNull('edited_at')
            ->whereRaw('ended_at > coalesce(last_heartbeat_at, started_at) + make_interval(mins => ?::int)', [$timeout])
            ->orderBy('id')
            ->get();

        $repaired = [];

        foreach ($overruns as $entry) {
            DB::transaction(function () use ($entry, $timeout): void {
                $endAt = $this->lastSignOfLife($entry);
                $wall = (int) $entry->started_at->diffInSeconds($endAt);
                $duration = max(0, min((int) $entry->duration_seconds, $wall));

                $entry->forceFill([
                    'ended_at' => $endAt,
                    'paused_at' => null,
                    'paused_seconds' => $wall - $duration,
                    'duration_seconds' => $duration,
                ])->save();

                $this->flag($entry, TimerFlag::heartbeatTimeout($timeout, $endAt->format('g:i a')));
                $this->refreshTaskTotal((int) $entry->task_id);
            });

            $repaired[] = (int) $entry->getKey();
        }

        return $repaired;
    }

    /**
     * Rule 2 — running longer than `settings.timer_max_session_hours`: pause it and flag it.
     *
     * Only unflagged entries are swept. Without that the rule fires again a minute after the
     * employee resumes, and then again, and a safeguard that cannot be acknowledged is one
     * people learn to work around. The flag is the record; it does not go away when they carry
     * on, and the Time page keeps saying the session was very long.
     *
     * @return list<int> the ids paused
     */
    public function pauseOverlongSessions(?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $maxHours = (float) $this->settings->get('timer_max_session_hours');

        if ($maxHours <= 0) {
            return [];
        }

        $deadline = $now->copy()->subSeconds((int) round($maxHours * 3600));

        $overlong = TimeEntry::query()
            ->running()
            ->whereNull('flagged_at')
            ->where('started_at', '<=', $deadline)
            ->orderBy('id')
            ->get();

        $paused = [];

        foreach ($overlong as $entry) {
            $this->pause($entry, $now, BreakReason::Auto);
            $this->flag($entry, TimerFlag::maxSession($maxHours), $now);

            $paused[] = (int) $entry->getKey();
        }

        return $paused;
    }

    /* ====================================================================== internals */

    /**
     * Ring the boards (flow F1, kind `timer`) — after the commit, through `TaskChanged`.
     *
     * **Who hears it is the privacy rule, not a courtesy.** A start, pause or resume changes
     * only who is timing the card, and that is shown to watchers (`TimeEntryPolicy::watchLive`)
     * and to the person whose timer it is — nobody else's board changes, so nobody else is rung
     * and the doorbell does not tell an employee that a colleague has started work. A stop moves
     * the task's total, which every viewer's card shows, so every viewer is rung. The payload is
     * `{task_id, kind}` either way; nobody learns a name from the frame.
     */
    private function announce(TimeEntry $entry, bool $everyViewer): void
    {
        $task = Task::query()->find($entry->task_id);

        if ($task === null) {
            return;
        }

        $viewerIds = $this->tasks->viewerIds($task);

        if (! $everyViewer) {
            $ownerId = (int) Employee::query()->whereKey($entry->employee_id)->value('user_id');

            $viewerIds = User::query()
                ->whereIn('id', $viewerIds)
                ->get()
                ->filter(fn (User $user): bool => (int) $user->getKey() === $ownerId
                    || Gate::forUser($user)->allows('watchLive', TimeEntry::class))
                ->map(fn (User $user): int => (int) $user->getKey())
                ->values()
                ->all();
        }

        event(new TaskChanged((int) $task->getKey(), 'timer', $viewerIds));
    }

    /**
     * A flag is a fact with a reason: the timestamp and the sentence are written together, and
     * there is no way to set one without the other.
     */
    private function flag(TimeEntry $entry, string $reason, ?Carbon $at = null): void
    {
        $entry->forceFill([
            'flagged_at' => $at ?? Carbon::now(),
            'flag_reason' => $reason,
        ])->save();
    }

    /**
     * The columns that close an entry, computed once and used by everything that closes one:
     * the ordinary stop, the watchdog's stop, and a replay that inserts an already-finished
     * session. Duration is wall clock minus pauses, and a pause can never be longer than the
     * session that contains it.
     *
     * @return array<string, mixed>
     */
    private function closure(Carbon $startedAt, Carbon $endedAt, int $pausedSeconds): array
    {
        $wall = (int) $startedAt->diffInSeconds($endedAt);
        $paused = max(0, min($pausedSeconds, $wall));

        return [
            'ended_at' => $endedAt,
            'paused_at' => null,
            'paused_seconds' => $paused,
            'duration_seconds' => $wall - $paused,
        ];
    }

    private function byClientUuid(string $clientUuid): ?TimeEntry
    {
        return TimeEntry::query()->where('client_uuid', $clientUuid)->first();
    }

    /**
     * Run a create that two requests may be making at once, and turn whichever unique index
     * catches it into the right answer.
     *
     * `time_entries_one_open_per_employee` means somebody already has a timer going — the
     * sentence the `if` upstream would have produced had it not been beaten by a millisecond.
     * `client_uuid` means this very batch arrived twice, and the row the other request wrote is
     * the answer.
     *
     * @param  callable(): TimeEntry  $create
     */
    private function createOrRecover(string $clientUuid, callable $create): TimeEntry
    {
        try {
            return DB::transaction($create);
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), TimeEntry::ONE_OPEN_INDEX)) {
                throw TimerStateException::alreadyOpen();
            }

            $existing = $this->byClientUuid($clientUuid);

            if ($existing !== null) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * `tasks.tracked_seconds` is a CACHE of this table, recomputed from it and never incremented.
     *
     * The column predates the timer — Phase 2 seeded it so the list had a Time tracked column —
     * so the rule is that the first real entry on a task takes the column over, and from then on
     * it is the sum of that task's counted entries and nothing else. An `+=` here would be a
     * second, drifting statement of a number this table already holds.
     *
     * Written with the query builder rather than the model on purpose: a task's `status` guard
     * (decision 2-9) fires on a model save, and a time entry is not a status move.
     */
    private function refreshTaskTotal(int $taskId): void
    {
        // General work has no task to total (decision 13-03); `(int) null` lands here as 0.
        if ($taskId <= 0) {
            return;
        }

        // `tracked()`, not `counted()`: a task's total includes an office/Admin task-timer
        // breakdown row, which is what that row is for — it is only a PERSON's hours that must
        // never see it (decision 12-73).
        $seconds = (int) TimeEntry::query()
            ->where('task_id', $taskId)
            ->stopped()
            ->tracked()
            ->sum('duration_seconds');

        DB::table('tasks')->where('id', $taskId)->update(['tracked_seconds' => $seconds]);
    }

    private function assertOpen(TimeEntry $entry): void
    {
        if ($entry->isStopped()) {
            throw TimerStateException::alreadyStopped();
        }
    }

    private function assertSaneRange(Carbon $startedAt, Carbon $endedAt): void
    {
        if ($endedAt->lessThanOrEqualTo($startedAt)) {
            throw TimerStateException::endsBeforeItStarts();
        }

        if ($endedAt->greaterThan(Carbon::now()->addMinute())) {
            throw TimerStateException::inTheFuture();
        }

        if ($startedAt->diffInSeconds($endedAt) > 86400) {
            throw TimerStateException::longerThanADay();
        }
    }

    /**
     * The local day an entry belongs to, in the app timezone (`settings.timezone`). Stored on
     * the row so "entries by day" is an index lookup and not a conversion inside a WHERE.
     */
    private function workDate(Carbon $at): string
    {
        return $at->copy()->setTimezone(config('app.timezone'))->toDateString();
    }

    /**
     * A browser clock that is ahead does not get to bank time that has not happened. A minute of
     * slack, because clock skew is normal and a refusal over four seconds is not.
     */
    private function notInTheFuture(Carbon $at): Carbon
    {
        $now = Carbon::now();

        // In the app's zone, always (brief 028). The widget sends `toISOString()` — UTC, `Z` —
        // and Eloquent writes a Carbon as `Y-m-d H:i:s` in ITS OWN zone with no offset, which
        // PostgreSQL then reads in the connection's zone (`Asia/Dhaka`). A UTC start was stored
        // six hours early, and every remote session started from the widget counted six hours
        // it never ran. Every client timestamp this service accepts passes through here.
        $at = $at->copy()->setTimezone((string) config('app.timezone'));

        return $at->greaterThan($now->copy()->addMinute()) ? $now : $at;
    }

    /** `settings.heartbeat_timeout_minutes`, never below a minute — rule 1's threshold. */
    private function heartbeatTimeoutMinutes(): int
    {
        return max(1, (int) $this->settings->get('heartbeat_timeout_minutes'));
    }

    /** The last moment the entry's client is known to have been there. */
    private function lastSignOfLife(TimeEntry $entry): Carbon
    {
        return ($entry->last_heartbeat_at ?? $entry->started_at)->copy();
    }

    /**
     * Rule 1's test, asked about one entry at one moment: has its client been silent for the
     * timeout or longer by `$at`? The same comparison `stopAbandoned()` makes in SQL.
     */
    private function isAbandonedAt(TimeEntry $entry, Carbon $at): bool
    {
        return $this->lastSignOfLife($entry)->lessThanOrEqualTo($at->copy()->subMinutes($this->heartbeatTimeoutMinutes()));
    }

    private function notBefore(Carbon $at, ?Carbon $floor): Carbon
    {
        if ($floor === null) {
            return $at;
        }

        return $at->lessThan($floor) ? $floor->copy() : $at;
    }

    private function latest(?Carbon $a, Carbon $b): Carbon
    {
        return $a === null || $b->greaterThan($a) ? $b->copy() : $a->copy();
    }
}
