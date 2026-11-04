<?php

namespace App\Services;

use App\Exceptions\AttendanceStateException;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Schedule;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\AttendanceDay;
use App\Support\AttendanceStatus;
use App\Support\AuditEvent;
use App\Support\TrackingMode;
use App\Support\Weekday;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Office attendance: clocking in and out, and what a day is (master prompt Part D §8, Phase 4).
 *
 * ## Every predicate is stated once, here
 *
 * A day's status is derived from the employee's own schedule and never assumed (decision 2-37).
 * There are four predicates and this file holds all four:
 *
 *   - `isWorkingDay()` — `schedules.working_days`. Off Day is its negation, and nothing
 *     anywhere hard-codes a working week. The seed's Sunday-to-Thursday is data.
 *   - `isLate()` — `schedules.start_time` plus `settings.late_grace_minutes`. **An employee
 *     with no `start_time` cannot be late**, which is the whole of the rule for a remote
 *     schedule and half of it for an office one with flexible hours.
 *   - `isHalfDay()` — less than half of `schedules.working_hours_per_day`, and only when
 *     `settings.half_day_auto` is on (it is off by default, so an Admin marks it).
 *   - `coveredByLeaveOrHoliday()` — Phase 5's skip rule, and the seam it plugs into. See below.
 *
 * None of them is repeated in a controller, a command or a Vue computed. `AttendanceDay` is
 * the one shape they answer in, so the roster row, the month cell and the clock-in widget
 * cannot disagree about Friday.
 *
 * ## The seams — one still open, one now closed
 *
 * **Holidays (Phase 5) — closed. Leave (Phase 5) — still open.**
 * `coveredByLeaveOrHoliday()` is called from exactly one place, `markAbsent()`, and its body
 * now holds the holiday half: `HolidayService::covers()`, which is the one place the `holidays`
 * table is read. The seam held exactly as designed — the command, the query that feeds it and
 * every test that does not name a holiday are untouched, and filling the method's body was the
 * whole of the change. The leave half (an approved `leave_requests` row whose window covers the
 * date) is marked inside the method for the agent building it.
 *
 * Note that holidays also changed `dayFor()`, which the leave half will not: the sweep skip and
 * the derived status are two different questions, and only one of them is this seam.
 *
 * **The remote timer's minutes — closed.** `trackedMinutes()` now sums `time_entries` for the
 * employee and the day, asking `approved_at is not null` and nothing else (decision 4-7). The
 * seam held: filling the method's body is the whole of the change, and the roster, the month
 * grid and every payload shape are exactly as they were — Tapu simply started reading
 * *"Remote — 2h 10m tracked"* instead of *"Remote"*. Hours waiting for an Admin's sign-off are
 * not in that figure; they are the approval queue's business, and this screen must not answer
 * for them (see the method).
 *
 * ## Tapu is never absent, and it is `tracking_mode` that says so
 *
 * `markAbsent()` is called only for `tracking_mode = office_attendance` employees, and Remote
 * is derived for `remote_timer` ones. Nowhere in this file is a role name compared: it is the
 * tracking mode that decides who clocks in, who is swept and who reads as Remote, exactly as
 * it decides who gets the widget. A remote employee moved onto the office clock starts being
 * swept the same day, with no list of names edited.
 */
class AttendanceService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly HolidayService $holidays,
        private readonly TimerService $timer,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * Tracked minutes already read, keyed `employeeId@Y-m-d`.
     *
     * Request-scoped: the service is resolved per request, so this never outlives the answer it
     * is caching. It exists so that `trackedMinutes()` can keep the one-employee-one-day
     * signature the seam was designed around while a roster or a month grid still costs one
     * query instead of one per row. See `primeTrackedMinutes()`.
     *
     * @var array<string, int>
     */
    private array $trackedMinutesCache = [];

    // -----------------------------------------------------------------------------------
    // The predicates
    // -----------------------------------------------------------------------------------

    /**
     * Does this employee's schedule say they work on this date?
     *
     * An employee with no schedule works no days. That is the honest reading — a missing
     * schedule is not an empty week, it is an unanswered question — and it is what keeps the
     * Accountant, who has no schedule at all, out of the absent sweep without being named.
     */
    public function isWorkingDay(?Schedule $schedule, CarbonInterface $date): bool
    {
        if ($schedule === null) {
            return false;
        }

        $days = $schedule->working_days;

        return is_array($days) && in_array(Weekday::of($date)->value, $days, true);
    }

    /**
     * The last moment an arrival still counts as Present, on the given date.
     *
     * Null when the schedule names no `start_time`, which is the one thing that makes lateness
     * unanswerable rather than false — the caller turns that into "cannot be late". The grace
     * is `settings.late_grace_minutes`, read through SettingsService; there is no literal 15
     * anywhere in this file.
     */
    public function latestOnTime(?Schedule $schedule, CarbonInterface $date): ?Carbon
    {
        if ($schedule?->start_time === null) {
            return null;
        }

        $start = Carbon::parse($date)->startOfDay()->setTimeFrom(Carbon::parse($schedule->start_time));

        return $start->addMinutes((int) $this->settings->get('late_grace_minutes'));
    }

    /**
     * Was this arrival late? Part D §8: "Late when clock-in is later than the schedule's
     * `start_time` + `settings.late_grace_minutes`".
     *
     * An employee with no `start_time` cannot be late — not "is late at midnight", not
     * "is never late because we guessed 09:00". There is nothing to be late for.
     */
    public function isLate(?Schedule $schedule, CarbonInterface $clockIn): bool
    {
        $deadline = $this->latestOnTime($schedule, $clockIn);

        return $deadline !== null && $clockIn->greaterThan($deadline);
    }

    /**
     * Was this a half day? Part D §8: "clock-out before half of `working_hours_per_day`, when
     * the setting `half_day_auto` is on; default off".
     *
     * With the setting off — which is the default, and how the agency runs today — this is
     * always false and Half Day is only ever an Admin's word. That is deliberate: a rule that
     * silently rewrites somebody's day from a clock-out they made at lunchtime for a dentist
     * appointment is a rule an Admin should have opted into.
     */
    public function isHalfDay(?Schedule $schedule, ?int $workedMinutes): bool
    {
        if ($schedule === null || $workedMinutes === null) {
            return false;
        }

        if (! (bool) $this->settings->get('half_day_auto')) {
            return false;
        }

        return $workedMinutes < (float) $schedule->working_hours_per_day * 60 / 2;
    }

    /**
     * **Phase 5 seam.** Is this day already covered by an approved leave request or a holiday?
     *
     * Part D §8 makes the absent sweep skip "days covered by an approved leave, a holiday, or
     * an off day". The off-day half is `isWorkingDay()` and is live now; the other two need
     * `leave_requests` and `holidays`, which Phase 5 creates.
     *
     * **The holiday half is filled (Phase 5).** It is `HolidayService::covers()` and nothing
     * else moved: `markAbsent()` already called this for every candidate, the command already
     * reported what it skipped, and the sweep's tests already passed a fixed date. The set-based
     * pre-load the seam asked for is `HolidayService::prime()`, so a roster or a month grid
     * still costs one query however many days or people ask — which is why this takes a date
     * rather than being buried in a `whereNotExists` that would have had to be rewritten.
     *
     * **The leave half is filled too (Phase 5).** It is `LeaveRequest::coversDate()`, asked of
     * the model rather than of `LeaveService` so that the two services do not
     * constructor-inject each other — see the body. It takes the *employee*, which the holiday
     * half does not: leave is a fact about a person and a holiday is a fact about the company,
     * which is also why only one of the two needed a per-employee signature.
     *
     * The seam is now closed on both sides and nothing else in Phase 4 moved to make room for
     * either half, which is exactly what decision 4-12 asked of it.
     */
    public function coveredByLeaveOrHoliday(Employee $employee, CarbonInterface $date): bool
    {
        // --- Holidays (Phase 5, filled) -------------------------------------------------
        //
        // The company calendar, asked through the one service that owns it. It takes no
        // employee because a holiday is a fact about the company: it is the same answer for
        // everybody, which is why `HolidayService::prime()` can read a whole range in one query
        // and why nothing here is per-person.
        if ($this->holidays->covers($date)) {
            return true;
        }

        // --- Approved leave (Phase 5, filled) -------------------------------------------
        //
        // An approved `leave_requests` row for THIS employee whose window covers `$date`. It is
        // the half that takes the employee, because leave is a fact about a person.
        //
        // It is asked of the MODEL rather than of `LeaveService`, and that is deliberate:
        // `LeaveService` already depends on this class for the working-day predicate, so a
        // service call here would have made two services constructor-inject each other.
        // `LeaveRequest::coversDate()` is one indexed EXISTS over `(start_date, end_date)`, and
        // it is the only statement of "on leave that day" in the application — the calendar,
        // the dashboard card and this sweep all read the same scopes.
        //
        // Nothing else in Phase 4 moved to make room for it, which is what decision 4-12 asked:
        // `markAbsent()` already called this for every candidate, `hq:mark-absent` already
        // reported what it skipped, and every test that does not name leave is untouched.
        return LeaveRequest::coversDate($employee, $date);
    }

    /**
     * Minutes the remote timer recorded for this employee on this date. **The seam, now wired.**
     *
     * It is `time_entries` summed by `employee_id` and `work_date`, asking the one question
     * every total in this application asks: `approved_at is not null` (decision 4-7, and
     * `TimeEntry::scopeCounted()` is the single spelling of it). Hours waiting for an Admin's
     * sign-off are deliberately **not** in here — they are not agreed hours, and the roster
     * saying "2h 10m tracked" about time nobody has signed off would be this screen quietly
     * answering a question the approval queue exists to answer.
     *
     * Null still means *not known*, and it is still not zero. A remote employee with no entries
     * on a day answers 0 — that is a measurement, and it reads *"Remote — 0m tracked"*, which is
     * true and is the answer somebody opening the roster at nine in the morning needs. Null now
     * only comes back for an employee the timer does not track at all, which is `dayFor()`'s
     * guard rather than this method's.
     *
     * It must stay a duration and nothing else — no target percentage, no ranking, no score
     * (Part H §1).
     *
     * ## Cost
     *
     * One query, and the callers that ask it many times in a row prime it first. `roster()`
     * primes one day for every employee on the roster and `month()` primes one employee's whole
     * month, both with a single grouped query, so neither is a query per row or per cell —
     * `month()` would otherwise have been thirty. `prime()` is what makes that possible without
     * this method's signature changing, which was the point of the seam.
     */
    public function trackedMinutes(Employee $employee, CarbonInterface $date): ?int
    {
        $key = $this->trackedKey((int) $employee->getKey(), Carbon::parse($date));

        if (array_key_exists($key, $this->trackedMinutesCache)) {
            return $this->trackedMinutesCache[$key];
        }

        $seconds = (int) TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', Carbon::parse($date)->toDateString())
            ->stopped()
            ->counted()
            ->sum('duration_seconds');

        return $this->trackedMinutesCache[$key] = intdiv($seconds, 60);
    }

    /**
     * Read a range of tracked minutes for a set of employees in one query.
     *
     * Everything `trackedMinutes()` asks afterwards for a day inside the range is answered from
     * here, INCLUDING the days with no entries: the zeroes are seeded across the whole range
     * first, so a day the timer never touched is a cache hit answering 0 rather than a miss that
     * goes back to the database to be told the same thing. Without that, a month of a remote
     * employee's grid would be one query for the month plus one for every quiet day in it.
     *
     * Public because the Company dashboard primes it too, and private state that only its own
     * class can fill is a class that forces every other caller into an N+1.
     *
     * @param  list<int>  $employeeIds
     */
    public function primeTrackedMinutes(array $employeeIds, CarbonInterface $from, CarbonInterface $to): void
    {
        if ($employeeIds === []) {
            return;
        }

        $from = Carbon::parse($from)->startOfDay();
        $to = Carbon::parse($to)->startOfDay();

        foreach ($employeeIds as $employeeId) {
            for ($day = $from->copy(); $day->lessThanOrEqualTo($to); $day->addDay()) {
                $this->trackedMinutesCache[$this->trackedKey((int) $employeeId, $day)] = 0;
            }
        }

        $rows = TimeEntry::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->stopped()
            ->counted()
            ->groupBy('employee_id', 'work_date')
            ->get(['employee_id', 'work_date', DB::raw('sum(duration_seconds) as total_seconds')]);

        foreach ($rows as $row) {
            $key = $this->trackedKey((int) $row->employee_id, Carbon::parse($row->work_date));

            $this->trackedMinutesCache[$key] = intdiv((int) $row->total_seconds, 60);
        }
    }

    private function trackedKey(int $employeeId, CarbonInterface $date): string
    {
        return $employeeId.'@'.Carbon::parse($date)->toDateString();
    }

    // -----------------------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------------------

    /**
     * Clock in. Writes Present or Late from the employee's own schedule.
     *
     * The whole thing is one transaction with the day's row locked, because the realistic
     * failure is not two people racing — it is one person on a phone at the door tapping twice
     * because the first tap did not obviously land. The second tap must read the first tap's
     * row, and then be refused with a sentence that names the time, not with a duplicate-key
     * error and not with a second row.
     *
     * A day that is already CLOSED (clocked in and out) is **re-opened** instead of refused —
     * decision 12-74, the client's "once a person stop the timer … its cant turn on in the
     * current day". The first `clock_in` stays, `clock_out` is cleared, a new attendance
     * session starts, and the next clock-out closes it and the day again. The gap between two
     * sessions is a break and is NOT worked time: `worked_minutes` is the sum of the closed
     * sessions (decision 12-76, superseding the "gap counts" clause of 12-74). Both the
     * Clock-in button and ▶'s "Clock in and start?" come through here, so the two paths cannot
     * disagree.
     */
    public function clockIn(Employee $employee, ?CarbonInterface $at = null): AttendanceRecord
    {
        $this->assertClocks($employee);

        $at = $at === null ? Carbon::now() : Carbon::parse($at);
        $date = $at->copy()->startOfDay();
        $schedule = $employee->schedule;

        if ($schedule === null) {
            throw AttendanceStateException::noSchedule();
        }

        if (! $this->isWorkingDay($schedule, $date)) {
            throw AttendanceStateException::notAWorkingDay(Weekday::of($date)->label());
        }

        return DB::transaction(function () use ($employee, $schedule, $at, $date): AttendanceRecord {
            $existing = AttendanceRecord::lockForDay((int) $employee->getKey(), $date);

            if ($existing?->clock_in !== null && $existing->clock_out !== null) {
                return $this->reopen($existing, $employee, $schedule, $at);
            }

            if ($existing?->clock_in !== null) {
                throw AttendanceStateException::alreadyClockedIn($existing->clock_in->format('g:i a'));
            }

            // A row with no clock-in can exist: the 23:55 sweep wrote an Absent, or an Admin
            // marked the day. Clocking in corrects it rather than colliding with it — the
            // unique index leaves no other option, and the correction is the right answer.
            $record = $existing ?? new AttendanceRecord([
                'employee_id' => $employee->getKey(),
                'date' => $date->toDateString(),
            ]);

            $record->clock_in = $at;
            $record->status = $this->isLate($schedule, $at)
                ? AttendanceStatus::Late
                : AttendanceStatus::Present;

            $record->save();

            $record->sessions()->create(['clock_in' => $at]);

            $this->auditClock(AuditEvent::AttendanceClockedIn, $record, $employee, $at, open: true);

            return $record;
        });
    }

    /**
     * Re-open a closed day (decision 12-74): keep the first `clock_in`, clear `clock_out`, and
     * start a new attendance session at `$at`. The gap since the last clock-out is a break and
     * is NOT worked time (decision 12-76, superseding that clause of 12-74).
     *
     * A legacy day with no session rows is first given one session spanning its clock-in and
     * clock-out, so the morning it already holds is not lost from the sum.
     *
     * A Half Day that `half_day_auto` wrote at the clock-out being undone is undone with it —
     * the status goes back to what the first clock-in earned, and the next clock-out judges the
     * whole day again. A Half Day an Admin set (`edited_by`) is theirs and stays. Called inside
     * `clockIn()`'s transaction, on the row it has locked.
     */
    private function reopen(AttendanceRecord $record, Employee $employee, Schedule $schedule, CarbonInterface $at): AttendanceRecord
    {
        if ($record->sessions()->doesntExist()) {
            $record->sessions()->create([
                'clock_in' => $record->clock_in,
                'clock_out' => $record->clock_out,
            ]);
        }

        $record->clock_out = null;

        if ($record->status === AttendanceStatus::HalfDay && $record->edited_by === null) {
            $record->status = $this->isLate($schedule, Carbon::parse($record->clock_in))
                ? AttendanceStatus::Late
                : AttendanceStatus::Present;
        }

        $record->save();

        $this->activity->record($record, 're-opened the day', $employee->user);

        $record->sessions()->create(['clock_in' => $at]);

        $this->auditClock(AuditEvent::AttendanceClockedIn, $record, $employee, $at, open: true);

        return $record;
    }

    /**
     * One Audit Log row per clock-in and clock-out (the client, item 12): the day, the time, which
     * session of the day it is, and the worked minutes once the session is closed. Written inside
     * the clock's own transaction, after the save, so a refused clock leaves no row.
     */
    private function auditClock(AuditEvent $event, AttendanceRecord $record, Employee $employee, CarbonInterface $at, bool $open): void
    {
        $record->unsetRelation('sessions');

        $this->audit->record($event, $record, null, [
            'date' => Carbon::parse($record->date)->format('Y-m-d'),
            'at' => Carbon::parse($at)->format('H:i'),
            'session' => $record->sessions()->count(),
            'worked_minutes' => $open ? null : $record->workedMinutes(),
        ], $employee->user);
    }

    /**
     * Clock out. Only `half_day_auto` may change the status here, and only downwards from a
     * day that was Present or Late — a clock-out never turns a Late morning into a Present one.
     */
    public function clockOut(Employee $employee, ?CarbonInterface $at = null): AttendanceRecord
    {
        $this->assertClocks($employee);

        $at = $at === null ? Carbon::now() : Carbon::parse($at);
        $date = $at->copy()->startOfDay();

        return DB::transaction(function () use ($employee, $at, $date): AttendanceRecord {
            $record = AttendanceRecord::lockForDay((int) $employee->getKey(), $date);

            if ($record === null || $record->clock_in === null) {
                throw AttendanceStateException::notClockedIn();
            }

            if ($record->clock_out !== null) {
                throw AttendanceStateException::alreadyClockedOut($record->clock_out->format('g:i a'));
            }

            if ($at->lessThan($record->clock_in)) {
                throw AttendanceStateException::clockOutBeforeClockIn();
            }

            $open = $record->sessions()->whereNull('clock_out')->lockForUpdate()->first();

            if ($open === null) {
                $record->sessions()->create(['clock_in' => $record->clock_in, 'clock_out' => $at]);
            } else {
                $open->clock_out = $at;
                $open->save();
            }

            $record->clock_out = $at;
            $record->unsetRelation('sessions');

            if ($this->isHalfDay($employee->schedule, $record->workedMinutes())) {
                $record->status = AttendanceStatus::HalfDay;
            }

            $record->save();

            $this->auditClock(AuditEvent::AttendanceClockedOut, $record, $employee, $at, open: false);

            // Flow F3: a task timer on the office clock runs INSIDE the clock-in and cannot
            // outlive it. Stopped at the clock-out's own moment, in the same transaction, so a
            // clock-out that fails leaves the timer exactly as it was.
            $this->timer->stopBreakdownFor($employee, Carbon::parse($at));

            return $record;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Closing the last tab clocks out (client doc 2026-10-05, item 1)
    |--------------------------------------------------------------------------
    |
    | The last goodERP tab's `pagehide` beacon (`POST /attendance/leaving`) only MARKS the
    | moment. Any sign of life afterwards — a full page load, the presence ping, the task-timer
    | heartbeat, all of which a reload or another open tab sends at once — cancels the mark.
    | `clockOutLeft()` (the timer sweep, every minute) clocks out AT the marked moment once the
    | mark is LEAVING_GRACE_SECONDS old and still standing. The same shape as
    | `TimerService::markLeaving()` / `stopLeft()`.
    */

    public const LEAVING_GRACE_SECONDS = 60;

    private const LEAVING_INDEX = 'attendance-leaving:index';

    private static function leavingKey(int $employeeId): string
    {
        return "attendance-leaving:{$employeeId}";
    }

    public function markLeaving(Employee $employee, ?CarbonInterface $at = null): void
    {
        if (! $this->clocks($employee) || ! $this->isClockedIn($employee)) {
            return;
        }

        $id = (int) $employee->getKey();

        Cache::put(self::leavingKey($id), ($at === null ? Carbon::now() : Carbon::parse($at))->toIso8601String(), 900);

        // The sweep reads this index first, so a minute with nobody leaving costs no query.
        $index = Cache::get(self::LEAVING_INDEX, []);
        Cache::put(self::LEAVING_INDEX, array_values(array_unique([...(is_array($index) ? $index : []), $id])), 900);
    }

    /** A page of this person's is alive: they did not leave. */
    public function stillHere(?Employee $employee): void
    {
        if ($employee !== null) {
            Cache::forget(self::leavingKey((int) $employee->getKey()));
        }
    }

    /**
     * Clock out everybody whose last tab closed at least LEAVING_GRACE_SECONDS ago with no sign
     * of life since — at the moment it closed.
     *
     * @return list<int> employee ids clocked out
     */
    public function clockOutLeft(?CarbonInterface $now = null): array
    {
        $now = $now === null ? Carbon::now() : Carbon::parse($now);

        $index = Cache::get(self::LEAVING_INDEX, []);
        $employeeIds = array_values(array_filter(is_array($index) ? $index : [], 'is_int'));

        // Nearly every minute nobody has left: no query at all.
        if ($employeeIds === []) {
            return [];
        }

        $marks = Cache::many(array_map(fn (int $id): string => self::leavingKey($id), $employeeIds));
        $done = [];
        $waiting = [];

        foreach ($employeeIds as $employeeId) {
            $raw = $marks[self::leavingKey($employeeId)] ?? null;

            if (! is_string($raw)) {
                continue;
            }

            $mark = Carbon::parse($raw)->setTimezone(config('app.timezone'));

            if ($mark->copy()->addSeconds(self::LEAVING_GRACE_SECONDS)->greaterThan($now)) {
                $waiting[] = $employeeId;

                continue;
            }

            Cache::forget(self::leavingKey($employeeId));

            $employee = Employee::query()->find($employeeId);

            if ($employee === null) {
                continue;
            }

            try {
                $this->clockOut($employee, $mark);
                $done[] = $employeeId;
            } catch (AttendanceStateException) {
                // Already clocked out, or the mark is from before the clock-in: nothing to do.
            }
        }

        // Only marks still inside their grace stay indexed; cancelled and spent ones drop out.
        $waiting === [] ? Cache::forget(self::LEAVING_INDEX) : Cache::put(self::LEAVING_INDEX, $waiting, 900);

        return $done;
    }

    /**
     * Clock out everybody clocked in right now whose every ERP tab has been silent for
     * `settings.attendance_silence_minutes` — a browser killed or a PC switched off sends no
     * `pagehide` beacon, so `clockOutLeft()` never hears of it. The alive moment is
     * `coalesce(users.last_alive_at, users.last_seen_at)` (a background tab still beats, see
     * `PresenceController::heartbeat()`); they are clocked out AT it, never before the open
     * session's clock-in. Someone the alive beat has never seen is not touched.
     *
     * @return list<int> employee ids clocked out
     */
    public function clockOutSilent(?CarbonInterface $now = null): array
    {
        $now = $now === null ? Carbon::now() : Carbon::parse($now);
        $cutoff = $now->copy()->subMinutes(max(1, (int) $this->settings->get('attendance_silence_minutes')));
        $cutoffString = $cutoff->toDateTimeString();

        // One query: today's open day per office employee, its open session's clock-in (the day's
        // clock-in for a legacy day with no session rows) and the user's last alive moment.
        $rows = DB::table('attendance_records as r')
            ->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('attendance_sessions as s', function ($join): void {
                $join->on('s.attendance_record_id', '=', 'r.id')->whereNull('s.clock_out');
            })
            ->where('e.tracking_mode', TrackingMode::OfficeAttendance->value)
            // Today's open day, and any earlier day still open — a PC switched off in the
            // evening, with nobody using the app overnight, is found the next morning.
            ->whereDate('r.date', '<=', $now->toDateString())
            ->whereNotNull('r.clock_in')
            ->whereNull('r.clock_out')
            // Only people the alive beat has seen: a browser still on the old page (before this
            // change) or a person who has never had a page open is left to the closed-tab flow.
            ->whereNotNull('u.last_alive_at')
            ->where('u.last_alive_at', '<', $cutoffString)
            ->get([
                'r.employee_id',
                DB::raw('coalesce(s.clock_in, r.clock_in) as session_in'),
                DB::raw('u.last_alive_at as alive_at'),
            ]);

        if ($rows->isEmpty()) {
            return [];
        }

        $employees = Employee::query()
            ->with(['schedule', 'user'])
            ->whereIn('id', $rows->pluck('employee_id')->all())
            ->get()
            ->keyBy('id');

        $done = [];

        foreach ($rows as $row) {
            $employee = $employees->get((int) $row->employee_id);

            if ($employee === null || ! $this->clocks($employee)) {
                continue;
            }

            $sessionIn = Carbon::parse($row->session_in);
            $at = $row->alive_at === null ? $sessionIn : Carbon::parse($row->alive_at);

            if ($at->lessThan($sessionIn)) {
                $at = $sessionIn;
            }

            try {
                $this->clockOut($employee, $at);
                $done[] = (int) $row->employee_id;
            } catch (AttendanceStateException) {
                // Already clocked out meanwhile, or nothing left to close: nothing to do.
            }
        }

        return $done;
    }

    /**
     * Is this office employee clocked in right now — today's record has a clock-in and no
     * clock-out? The check ▶ on a task card makes before an office/Admin timer may run.
     */
    public function isClockedIn(Employee $employee, ?CarbonInterface $at = null): bool
    {
        $date = ($at === null ? Carbon::now() : Carbon::parse($at))->copy()->startOfDay();

        return AttendanceRecord::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('date', $date->toDateString())
            ->whereNotNull('clock_in')
            ->whereNull('clock_out')
            ->exists();
    }

    /**
     * An Admin's correction, with the reason it was made, audit-logged with old and new.
     *
     * An attendance record is the basis of somebody's pay in Phase 9, so a silent edit to one
     * is precisely the thing an audit log exists for. Three properties this method has, each
     * for that reason:
     *
     *   - the **reason is required** by the Form Request and stored in `note`, which Part D
     *     §20 gives this table as its one free-text column;
     *   - the audit row carries `old_value` and `new_value` in the same shape
     *     (`AttendanceRecord::auditValues()`), so a reader diffs them by eye;
     *   - a day with **no row yet** is an upsert, because an Admin marking an absence that the
     *     sweep has not swept yet is the same act as correcting one it has, and two endpoints
     *     for one act is two places for the audit row to be forgotten.
     *
     * `edited_by` is stamped on the row as well as recorded in the log. The log is the history;
     * the column is what lets a month grid mark a corrected day without a query per cell.
     *
     * @param  array{status: AttendanceStatus, clock_in: ?CarbonInterface, clock_out: ?CarbonInterface, note: string}  $attributes
     */
    public function edit(Employee $employee, CarbonInterface $date, array $attributes, User $actor): AttendanceRecord
    {
        $date = Carbon::parse($date)->startOfDay();

        // The same rule `AttendanceRecordPolicy::update()` refuses on, asserted here as well so
        // that no caller — a future command, a seeder, a console one-liner — can put an
        // attendance row on somebody the office clock does not track. This is the sentence
        // "Tapu is never Absent" is written in: with no row possible, no derivation and no
        // sweep can produce one.
        if (! $this->clocks($employee)) {
            throw AttendanceStateException::notOfficeAttendance($employee->user?->name ?? 'That employee');
        }

        if ($date->isFuture()) {
            throw AttendanceStateException::futureDay();
        }

        $clockIn = $attributes['clock_in'] === null ? null : $date->copy()->setTimeFrom(Carbon::parse($attributes['clock_in']));
        $clockOut = $attributes['clock_out'] === null ? null : $date->copy()->setTimeFrom(Carbon::parse($attributes['clock_out']));

        if ($clockIn !== null && $clockOut !== null && $clockOut->lessThan($clockIn)) {
            throw AttendanceStateException::clockOutBeforeClockIn();
        }

        return DB::transaction(function () use ($employee, $date, $attributes, $clockIn, $clockOut, $actor): AttendanceRecord {
            $record = AttendanceRecord::lockForDay((int) $employee->getKey(), $date);
            $creating = $record === null;

            $record ??= new AttendanceRecord([
                'employee_id' => $employee->getKey(),
                'date' => $date->toDateString(),
            ]);

            // Read BEFORE the write, and null on a day that had no row — which is what makes
            // "the Admin invented this day" and "the Admin changed this day" different rows in
            // the log rather than the same one.
            $old = $creating ? null : $record->auditValues();

            $record->status = $attributes['status'];
            $record->clock_in = $clockIn;
            $record->clock_out = $clockOut;
            $record->note = $attributes['note'];
            $record->edited_by = $actor->getKey();
            $record->save();

            // A change to the times collapses the day to the one session the Admin typed
            // (decision 12-76); a status- or note-only edit leaves the sessions as they were.
            // Compared to the minute: the dialog sends back the HH:mm it was shown, so a stored
            // 09:03:27 must read as unchanged when the Admin only touched the status.
            $minute = fn (?string $iso): ?string => $iso === null ? null : Carbon::parse($iso)->format('Y-m-d H:i');

            if ($creating
                || $clockIn?->format('Y-m-d H:i') !== $minute($old['clock_in'])
                || $clockOut?->format('Y-m-d H:i') !== $minute($old['clock_out'])) {
                $record->sessions()->delete();

                if ($clockIn !== null) {
                    $record->sessions()->create(['clock_in' => $clockIn, 'clock_out' => $clockOut]);
                }
            }

            $this->audit->record(
                AuditEvent::AttendanceEdited,
                $record,
                $old,
                $record->auditValues(),
                $actor,
            );

            return $record->fresh(['editor']) ?? $record;
        });
    }

    /**
     * The sweep's one write: mark a scheduled working day with no record Absent.
     *
     * Returns whether a row went in, so `hq:mark-absent` can report what it did without a
     * second query. Every reason to skip is asked here rather than in the command, so the rule
     * is one statement and the command is a loop: not tracked by the office clock, not a
     * working day, already has a record, or — the Phase 5 seam — covered by approved leave or a
     * holiday.
     */
    public function markAbsent(Employee $employee, CarbonInterface $date): bool
    {
        $date = Carbon::parse($date)->startOfDay();

        if ($employee->tracking_mode !== TrackingMode::OfficeAttendance) {
            return false;
        }

        if (! $this->isWorkingDay($employee->schedule, $date)) {
            return false;
        }

        if ($this->coveredByLeaveOrHoliday($employee, $date)) {
            return false;
        }

        // insertOrIgnore against unique(employee_id, date): somebody clocking in at 23:54 wins,
        // and a retried job writes nothing twice (decision 3-1).
        return AttendanceRecord::insertIfAbsent([
            'employee_id' => $employee->getKey(),
            'date' => $date->toDateString(),
            'status' => AttendanceStatus::Absent->value,
        ]);
    }

    // -----------------------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------------------

    /**
     * What this day was, for this employee. The single derivation.
     *
     * The order of the four questions is the rule, and it is not arbitrary:
     *
     *   1. **A record wins.** Somebody clocked in, an Admin wrote it, or the sweep did. Nothing
     *      derived may overrule a row that says what happened.
     *   2. **Off Day**, from the schedule. It comes before Remote so that Tapu's Friday reads
     *      as the day off it is, rather than as a remote day with no time on it: the schedule
     *      is the calendar for everybody, however their work is tracked.
     *   3. **Remote**, from `tracking_mode`. A remote-timer employee never clocks in, so a
     *      scheduled working day of theirs is Remote — and never Absent. The minutes beside it
     *      are `trackedMinutes()`, the seam.
     *   4. **No status.** A scheduled working day with no row yet: today before anybody
     *      arrived, and a past day the 23:55 sweep has not reached. It is printed as *No
     *      record*, never as Absent, because Absent is a word the sweep writes down and
     *      guessing it at 10 a.m. would put it on a pay record with nothing behind it.
     *
     * ## Where Holiday slots in — between 2 and 3 (Phase 5)
     *
     * **Holiday comes after Off Day and before Remote**, and both halves of that are the same
     * argument rule 2 already makes:
     *
     *   - *After Off Day*, because a public holiday landing on somebody's own non-working day
     *     is not news. Friday is already off for them, and the more specific statement about
     *     **this person's** week beats the company-wide one.
     *   - *Before Remote*, because the company calendar applies to everybody however their work
     *     is tracked — the same sentence rule 2 uses about the schedule. So on Victory Day
     *     Tapu's day reads Holiday, not Remote. His tracked minutes still ride along beside it:
     *     somebody who chose to work on a holiday worked, and the figure says so.
     *
     * And it is **derived here, stored nowhere** — decision 4-9 applied a third time, after Off
     * Day and Remote. That is what makes adding or removing a holiday change what a PAST day
     * reads: the grid asks the table every time it is drawn, so 16 December turns into Victory
     * Day across every month already rendered, and turns back if the row is deleted. The one
     * day it cannot change is a day that already has a record — rule 1 still wins, because
     * somebody clocking in is what actually happened, and an Admin who wants that day to read
     * otherwise edits the row with a reason.
     */
    public function dayFor(Employee $employee, CarbonInterface $date, ?AttendanceRecord $record = null): AttendanceDay
    {
        $date = Carbon::parse($date)->startOfDay();
        $today = Carbon::today();
        $scheduled = $this->isWorkingDay($employee->schedule, $date);
        // Asked for every day, holiday or not — `HolidayService` answers from a primed range
        // where the caller primed one, so a month grid is one query and not thirty.
        $holiday = $this->holidays->nameFor($date);

        $status = match (true) {
            $record !== null => $record->status,
            ! $scheduled => AttendanceStatus::OffDay,
            $holiday !== null => AttendanceStatus::Holiday,
            $employee->tracking_mode === TrackingMode::RemoteTimer => AttendanceStatus::Remote,
            default => null,
        };

        return new AttendanceDay(
            date: $date,
            status: $status,
            record: $record,
            // The NAME travels whether or not the status is Holiday: a day off that happens to
            // be Eid should say so in the cell, and a day somebody clocked in on should say
            // which holiday they worked through. The status answers "was the office open"; the
            // name answers "why".
            holidayName: $holiday,
            workedMinutes: $record?->workedMinutes(),
            trackedMinutes: $employee->tracking_mode === TrackingMode::RemoteTimer
                ? $this->trackedMinutes($employee, $date)
                : null,
            scheduled: $scheduled,
            isToday: $date->isSameDay($today),
            isFuture: $date->greaterThan($today),
        );
    }

    /**
     * Every day of the month containing `$anyDayInMonth`, in order.
     *
     * One query for the month's rows and then one `dayFor()` per day — never a query per cell.
     * Days after today are included and carry `is_future`: a month grid that stopped at today
     * would reflow every morning, and the schedule already has something true to say about
     * next Tuesday.
     *
     * @return Collection<int, AttendanceDay>
     */
    public function month(Employee $employee, CarbonInterface $anyDayInMonth): Collection
    {
        $start = Carbon::parse($anyDayInMonth)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $records = AttendanceRecord::keyByDate(
            $employee->attendanceRecords()
                ->between($start, $end)
                ->with(['editor', 'sessions'])
                ->get()
                ->toBase(),
        );

        // One query for the month's tracked minutes, before the loop asks for them a day at a
        // time. Only for somebody the timer tracks: an office employee's cells never ask.
        if ($employee->tracking_mode === TrackingMode::RemoteTimer) {
            $this->primeTrackedMinutes([(int) $employee->getKey()], $start, $end);
        }

        // And one for the month's holidays, for the same reason: every cell asks, so without
        // this a thirty-day grid would be thirty queries. The days with no holiday are cached
        // as misses too — see HolidayService::prime().
        $this->holidays->prime($start, $end);

        $days = new Collection;

        for ($day = $start->copy(); $day->lessThanOrEqualTo($end); $day->addDay()) {
            $days->push($this->dayFor($employee, $day, $records[$day->toDateString()] ?? null));
        }

        return $days;
    }

    /**
     * Today's roster: one row per tracked employee, in one query plus one per-employee
     * derivation.
     *
     * Scoped by `Employee::attendanceVisibleTo()`, which is the same scope the month page uses
     * — so a Manager's roster is their team and an Admin's is the agency, without this method
     * knowing either word.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function roster(?User $viewer, CarbonInterface $date): Collection
    {
        $date = Carbon::parse($date)->startOfDay();

        // One query for the day, however many rows the roster has: a holiday is a fact about
        // the company, so every row would otherwise ask the same question about the same date.
        $this->holidays->prime($date, $date);

        $employees = Employee::query()
            ->attendanceVisibleTo($viewer)
            ->tracked()
            ->with(['user', 'role', 'schedule'])
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->orderBy('users.name')
            ->select('employees.*')
            ->get();

        $records = AttendanceRecord::query()
            ->forDate($date)
            ->whereIn('employee_id', $employees->modelKeys())
            ->with(['editor', 'sessions'])
            ->get()
            ->keyBy('employee_id');

        // The remote half of the roster, in one query rather than one per row. Only the
        // timer-tracked employees are in it, because they are the only rows that ask.
        $this->primeTrackedMinutes(
            $employees
                ->filter(fn (Employee $employee): bool => $employee->tracking_mode === TrackingMode::RemoteTimer)
                ->map(fn (Employee $employee): int => (int) $employee->getKey())
                ->values()
                ->all(),
            $date,
            $date,
        );

        return $employees->map(function (Employee $employee) use ($date, $records, $viewer): array {
            $day = $this->dayFor($employee, $date, $records[$employee->getKey()] ?? null);

            return [
                'employee' => [
                    'id' => $employee->getKey(),
                    'name' => $employee->user?->name ?? 'Unknown',
                    'role' => $employee->role?->name,
                    'employee_number' => $employee->employee_number,
                    'tracking_mode' => $employee->tracking_mode->value,
                ],
                // Per row, resolved by the policy on the server — so the roster does not draw
                // an Edit control on a remote employee's Remote row, which is a control the
                // endpoint would refuse (DESIGN.md §5.11).
                'can_edit' => $viewer !== null
                    && Gate::forUser($viewer)->allows('update', [AttendanceRecord::class, $employee]),
                ...$day->toArray(),
            ];
        })->values();
    }

    /**
     * How many of the roster's rows carry each status, in Part D §8's order.
     *
     * Counts, and nothing but counts. It says four people are in and one is late; it does not
     * say who is doing well (Part H §1).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{key: string, label: string, tone: string, count: int}>
     */
    public function rosterSummary(Collection $rows): array
    {
        $counts = $rows->countBy(fn (array $row): string => (string) ($row['status'] ?? 'none'));

        return array_map(fn (AttendanceStatus $status): array => [
            'key' => $status->value,
            'label' => $status->label(),
            'tone' => $status->tone(),
            'count' => (int) $counts->get($status->value, 0),
        ], AttendanceStatus::cases());
    }

    /**
     * Only somebody on the office clock may press it. `TrackingMode::OfficeAttendance` is the
     * fact that decides, not the role name: both Admins, and Yaseen, clock in; Tapu's day is
     * the timer's and the Accountant's is tracked by nothing.
     */
    public function clocks(?Employee $employee): bool
    {
        return $employee?->tracking_mode === TrackingMode::OfficeAttendance;
    }

    private function assertClocks(Employee $employee): void
    {
        if (! $this->clocks($employee)) {
            throw AttendanceStateException::notClocked();
        }
    }
}
