<?php

namespace App\Services;

use App\Exceptions\EarlyFinishReasonRequired;
use App\Models\EarlyFinishReason;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Support\TrackingMode;
use Illuminate\Support\Carbon;

/**
 * The remote main timer's day rules (December 2026, decision 13-03).
 *
 * *"kono din early checkout diye thakle porerdin timetraker on korar shomoy just reason likhte
 * hobe"* — if a remote person's last working day ended below their daily target, the next time
 * they start work they write why. This class answers "is a reason owed, for which day" and
 * stores it; every place that can START a remote person's day (the Chrome extension, the Windows
 * app, the website widget, ▶ on a task card) asks `assertMayStart()` first.
 *
 * ## What counts as finishing early
 *
 *   - Remote-timer people only. The office clock has its own late / half-day rules.
 *   - Their LAST day with counted hours before today — a day with no hours at all is absence or
 *     leave, not an early finish, and asking about it is the attendance screen's business.
 *   - Only a working day of their schedule, and not covered by a holiday or their own approved
 *     leave (`AttendanceService`, the one statement of both).
 *   - Counted hours below the daily target by more than `GRACE_SECONDS`. No target, no rule.
 *   - At most `LOOKBACK_DAYS` back, so a person returning from a long absence is not asked about
 *     a day nobody remembers.
 *
 * A reason is asked once: the row for that day, once written, settles it.
 */
class WorkDayService
{
    public const GRACE_SECONDS = 300;

    public const LOOKBACK_DAYS = 14;

    public function __construct(
        private readonly TimerService $timer,
        private readonly AttendanceService $attendance,
    ) {}

    /**
     * The short day a reason is owed for, or null.
     *
     * @return array{date: string, worked_seconds: int, target_seconds: int}|null
     */
    public function earlyFinishOwed(Employee $employee, ?Carbon $now = null): ?array
    {
        if ($employee->tracking_mode !== TrackingMode::RemoteTimer) {
            return null;
        }

        $target = $this->timer->targetSecondsFor($employee);

        if ($target === null || $target <= 0) {
            return null;
        }

        $today = ($now ?? Carbon::now())->copy()->startOfDay();

        $last = TimeEntry::query()
            ->where('employee_id', $employee->getKey())
            ->where('work_date', '<', $today->toDateString())
            ->where('work_date', '>=', $today->copy()->subDays(self::LOOKBACK_DAYS)->toDateString())
            ->stopped()
            ->counted()
            ->max('work_date');

        if ($last === null) {
            return null;
        }

        $day = Carbon::parse(substr((string) $last, 0, 10))->startOfDay();

        if (EarlyFinishReason::query()->where('employee_id', $employee->getKey())->whereDate('work_date', $day->toDateString())->exists()) {
            return null;
        }

        if (! $this->attendance->isWorkingDay($employee->schedule, $day) || $this->attendance->coveredByLeaveOrHoliday($employee, $day)) {
            return null;
        }

        $worked = $this->timer->countedSecondsOn($employee, $day);

        if ($worked >= $target - self::GRACE_SECONDS) {
            return null;
        }

        return ['date' => $day->toDateString(), 'worked_seconds' => $worked, 'target_seconds' => $target];
    }

    /**
     * Called before a remote day starts. With a reason owed: store `$reason` if one came with the
     * request, otherwise refuse with the day it is owed for, so the client can ask.
     *
     * @throws EarlyFinishReasonRequired
     */
    public function assertMayStart(Employee $employee, ?string $reason): void
    {
        $owed = $this->earlyFinishOwed($employee);

        if ($owed === null) {
            return;
        }

        $reason = trim((string) $reason);

        if (mb_strlen($reason) < 3) {
            throw new EarlyFinishReasonRequired($owed);
        }

        EarlyFinishReason::query()->firstOrCreate(
            ['employee_id' => $employee->getKey(), 'work_date' => $owed['date']],
            [
                'worked_seconds' => $owed['worked_seconds'],
                'target_seconds' => $owed['target_seconds'],
                'reason' => mb_substr($reason, 0, 500),
            ],
        );
    }
}
