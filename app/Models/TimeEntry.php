<?php

namespace App\Models;

use App\Support\Permission;
use App\Support\TimeEntryType;
use Database\Factories\TimeEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One stretch of tracked work (master prompt Part D §7).
 *
 * ## Running, paused and stopped are read, never stored
 *
 * The three states are the two nullable timestamps that cause them, and the scopes below are the
 * single spelling of each predicate — the same one the partial unique index in the migration is
 * written against. Adding a `state` column would be a second statement of the same three facts
 * (decision 2-37), and the pair would first disagree on the day a watchdog stop forgot to keep
 * them in step.
 *
 * ## Duration
 *
 * `duration_seconds` is a FACT about a finished entry, written once at stop. While the entry is
 * open its duration is a question about `now()`, so it is null on the row and answered by
 * `elapsedSeconds()`. Nothing anywhere adds a running entry into a stored total.
 */
#[Fillable([
    'employee_id',
    'task_id',
    'project_id',
    'work_date',
    'started_at',
    'ended_at',
    'paused_at',
    'paused_seconds',
    'duration_seconds',
    'entry_type',
    'client_uuid',
    'last_heartbeat_at',
    'flagged_at',
    'flag_reason',
    'approved_at',
    'approved_by',
    'rejected_at',
    'rejected_by',
    'rejection_reason',
    'reason',
    'edited_at',
    'edited_by',
    'counts_toward_hours',
])]
class TimeEntry extends Model
{
    /** @use HasFactory<TimeEntryFactory> */
    use HasFactory;

    /**
     * The name of the partial unique index that guarantees one open entry per employee. Read by
     * TimerService when it turns a race into a sentence — see the catch block there.
     */
    public const ONE_OPEN_INDEX = 'time_entries_one_open_per_employee';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'paused_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'flagged_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'edited_at' => 'datetime',
            'entry_type' => TimeEntryType::class,
            'paused_seconds' => 'integer',
            'duration_seconds' => 'integer',
            'counts_toward_hours' => 'boolean',
            'idle_pending_from' => 'datetime',
            'idle_auto_paused_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** Every pause of this entry and why (decision 13-03). */
    public function breaks(): HasMany
    {
        return $this->hasMany(TimeEntryBreak::class);
    }

    /** General work: a stretch of the remote main timer with no task chosen (decision 13-03). */
    public function isGeneralWork(): bool
    {
        return $this->task_id === null;
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    /**
     * @return HasMany<ActivitySample, $this>
     */
    public function activitySamples(): HasMany
    {
        return $this->hasMany(ActivitySample::class);
    }

    /**
     * @return HasMany<ActivitySite, $this>
     */
    public function activitySites(): HasMany
    {
        return $this->hasMany(ActivitySite::class);
    }

    /**
     * @return HasMany<IdleDecision, $this>
     */
    public function idleDecisions(): HasMany
    {
        return $this->hasMany(IdleDecision::class);
    }

    /* ------------------------------------------------------------ the three states */

    /** Open: started and not finished. Running OR paused — both block a second timer. */
    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    public function isRunning(): bool
    {
        return $this->ended_at === null && $this->paused_at === null;
    }

    public function isPaused(): bool
    {
        return $this->ended_at === null && $this->paused_at !== null;
    }

    public function isStopped(): bool
    {
        return $this->ended_at !== null;
    }

    public function isFlagged(): bool
    {
        return $this->flagged_at !== null;
    }

    /**
     * The one question every total asks. A manual entry awaiting approval answers false, and so
     * does an office/Admin task-timer entry (decision 12-73): that row is a breakdown of a day
     * the office clock already measured, and counting it would count the day twice.
     */
    public function counts(): bool
    {
        return $this->approved_at !== null && $this->countsTowardHours();
    }

    /**
     * Is this row somebody's hours, or a breakdown of hours the office clock already holds?
     * Null (a model built without the column) reads as the column's default, true.
     */
    public function countsTowardHours(): bool
    {
        return $this->counts_toward_hours !== false;
    }

    /**
     * A finished entry that nobody has signed off yet — approved or refused.
     *
     * Deliberately unchanged in meaning by the arrival of rejection: an entry somebody REFUSED
     * is not awaiting anything, so it drops out of here and out of the Admin's queue, while
     * still answering `counts()` false exactly as it did while it waited. That is what decision
     * 4-7 buys — the total's predicate never learned a new word.
     */
    public function awaitsApproval(): bool
    {
        return $this->isStopped() && $this->approved_at === null && $this->rejected_at === null;
    }

    /** Somebody looked at this entry and refused it. The hours stay; they do not count. */
    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    /**
     * One word for where this entry stands with an approver, for a payload and for a screen
     * that must not carry state in colour alone (DESIGN.md §5.6).
     *
     * `counted` covers both an auto entry the system signed off at stop and a manual one an
     * Admin approved: the difference between them is `approved_by`, not whether it counts.
     */
    public function approvalKey(): string
    {
        return match (true) {
            ! $this->isStopped() => 'open',
            $this->isRejected() => 'rejected',
            $this->counts() => 'counted',
            default => 'pending',
        };
    }

    /** One word for the state, for a payload and for a screen that must not use colour alone. */
    public function stateKey(): string
    {
        return match (true) {
            $this->isRunning() => 'running',
            $this->isPaused() => 'paused',
            default => 'stopped',
        };
    }

    /**
     * The row as an approval decision sees it, for `audit_logs`' old and new values.
     *
     * Both sides of a decision in one shape, so a reader diffs them by eye — the same contract
     * `AttendanceRecord::auditValues()` keeps for a corrected day. `duration_seconds` rides
     * along although a decision never changes it: it is the number being ruled on, and a log
     * entry saying only "approved: true" leaves the reader to go and find out what for.
     *
     * `counts` is derived and included on purpose. It is the one thing a reader actually wants
     * from this log — whether these hours are in somebody's total — and deriving it at read time
     * from a `approved_at` that may since have been cleared is how a trail stops being a trail.
     *
     * @return array<string, mixed>
     */
    public function approvalAuditValues(): array
    {
        return [
            'duration_seconds' => $this->duration_seconds,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by' => $this->approved_by,
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejected_by' => $this->rejected_by,
            'rejection_reason' => $this->rejection_reason,
            'counts' => $this->counts(),
        ];
    }

    /* ------------------------------------------------------------------- the maths */

    /**
     * Seconds of work in this entry as of `$now`: wall clock minus every pause.
     *
     * A stopped entry answers from its stored `duration_seconds`, because that is what was
     * agreed at stop and a later clock change must not move it. An open entry is measured, and a
     * paused one is measured to the moment it was paused — which is the whole point of pausing.
     */
    public function elapsedSeconds(?Carbon $now = null): int
    {
        if ($this->isStopped()) {
            return (int) $this->duration_seconds;
        }

        $until = $this->paused_at ?? ($now ?? Carbon::now());

        $seconds = $this->started_at->diffInSeconds($until, false) - (int) $this->paused_seconds;

        // A clock that went backwards, or a `now` handed in from before the start, is not
        // negative work.
        return max(0, (int) $seconds);
    }

    /**
     * Seconds spent paused as of `$now`, including the pause that is still open.
     */
    public function pausedSeconds(?Carbon $now = null): int
    {
        $accumulated = (int) $this->paused_seconds;

        if ($this->paused_at === null) {
            return $accumulated;
        }

        return $accumulated + max(0, (int) $this->paused_at->diffInSeconds($now ?? Carbon::now(), false));
    }

    /* -------------------------------------------------------------------- the scopes */

    /**
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /**
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeRunning(Builder $query): void
    {
        $query->whereNull('ended_at')->whereNull('paused_at');
    }

    /**
     * @param  Builder<TimeEntry>  $query
     */
    public function scopePaused(Builder $query): void
    {
        $query->whereNull('ended_at')->whereNotNull('paused_at');
    }

    /**
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeStopped(Builder $query): void
    {
        $query->whereNotNull('ended_at');
    }

    /**
     * Entries that count toward a total. The single predicate: somebody (or the system) approved
     * it, and it is somebody's hours rather than a task-timer breakdown (decision 12-73). See
     * both migrations' docblocks.
     *
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeCounted(Builder $query): void
    {
        $query->whereNotNull('time_entries.approved_at')->where('time_entries.counts_toward_hours', true);
    }

    /**
     * Rows that are somebody's hours at all — every row but an office/Admin task-timer
     * breakdown (decision 12-73). `scopeCounted()` is this plus approval; a screen that lists
     * a person's hours rather than summing them (the timesheet) asks this one.
     *
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeCountsTowardHours(Builder $query): void
    {
        $query->where('time_entries.counts_toward_hours', true);
    }

    /**
     * What a TASK has had spent on it: approved, whether or not it is anybody's hours. The one
     * predicate `tasks.tracked_seconds` is recomputed from — the task total is exactly what the
     * breakdown rows exist for (decision 12-73). Never use it for a person's hours.
     *
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeTracked(Builder $query): void
    {
        $query->whereNotNull('time_entries.approved_at');
    }

    /**
     * The approval queue: finished, and nobody has ruled on it yet.
     *
     * The single spelling of `awaitsApproval()` as SQL, and the predicate the partial index
     * `time_entries_awaiting_decision` is written against — the same discipline `scopeCounted`
     * keeps for `counts()`. A screen, a count and an index that each spelled this differently
     * would eventually disagree about how many entries are waiting.
     *
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeAwaitingDecision(Builder $query): void
    {
        $query->whereNotNull('ended_at')->whereNull('approved_at')->whereNull('rejected_at');
    }

    /**
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeRejected(Builder $query): void
    {
        $query->whereNotNull('rejected_at');
    }

    /**
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeFlagged(Builder $query): void
    {
        $query->whereNotNull('flagged_at');
    }

    /**
     * Everything this user may see. `Task::visibleTo()`'s shape, for this table.
     *
     * An employee sees their own entries and nobody else's, which is what makes another
     * employee's entry ABSENT rather than refused: every controller resolves through this scope
     * and `firstOrFail()`, so a foreign id answers 404 (Part C §1).
     *
     * Whoever manages other people's attendance — the Admin, and a Manager — sees every entry,
     * because Admin → Workforce → Time is their screen. That screen is a later slice; the
     * predicate is stated here once so that the slice which builds it does not write a second
     * one in a controller (decision 2-37).
     *
     * @param  Builder<TimeEntry>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->isActive() && $user->hasPermission(Permission::AttendanceManageOthers)) {
            return;
        }

        $employeeId = $user->employee?->getKey();

        if ($employeeId === null) {
            // Not an employee at all: sees nothing, rather than everything.
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('time_entries.employee_id', $employeeId);
    }
}
