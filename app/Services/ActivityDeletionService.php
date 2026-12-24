<?php

namespace App\Services;

use App\Models\ActivityDeletion;
use App\Models\ActivityProgram;
use App\Models\ActivitySite;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\AuditEvent;
use App\Support\SiteKind;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A person deletes a program or a website from their own activity day (decision 13-13).
 *
 * The name goes for good. The work time does not change: the minutes stay, and an Admin sees that
 * something was deleted and how long it had, never what it was.
 */
class ActivityDeletionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** The seconds it had, or null when the person has no such row on that day. */
    public function delete(Employee $employee, Carbon $day, string $kind, string $name, User $actor): ?int
    {
        return DB::transaction(function () use ($employee, $day, $kind, $name, $actor): ?int {
            $entries = TimeEntry::query()
                ->where('employee_id', $employee->getKey())
                ->whereDate('work_date', $day->toDateString())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $rows = $kind === ActivityDeletion::PROGRAM
                ? ActivityProgram::query()->where('program', $name)
                : ActivitySite::query()->where('kind', SiteKind::Site->value)->where('host', $name);

            $rows = $rows->whereIn('time_entry_id', $entries->modelKeys())->lockForUpdate()->get(['id', 'seconds']);

            if ($rows->isEmpty()) {
                return null;
            }

            $seconds = (int) $rows->sum('seconds');
            ($kind === ActivityDeletion::PROGRAM ? ActivityProgram::query() : ActivitySite::query())
                ->whereIn('id', $rows->modelKeys())
                ->delete();

            ActivityDeletion::query()->create([
                'employee_id' => $employee->getKey(),
                'work_date' => $day->toDateString(),
                'kind' => $kind,
                'seconds' => $seconds,
            ]);

            $this->audit->record(AuditEvent::ActivityDeleted, $entries->first(), null, [
                'day' => $day->toDateString(),
                'kind' => $kind,
                'seconds' => $seconds,
            ], $actor);

            return $seconds;
        });
    }

    /**
     * What was deleted from one day, per kind.
     *
     * @return array{programs: array{count: int, seconds: int}, sites: array{count: int, seconds: int}}
     */
    public function forDay(Employee $employee, Carbon $day): array
    {
        $rows = ActivityDeletion::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $day->toDateString())
            ->get()
            ->groupBy('kind');

        $of = fn (string $kind): array => [
            'count' => $rows->get($kind)?->count() ?? 0,
            'seconds' => (int) ($rows->get($kind)?->sum('seconds') ?? 0),
        ];

        return ['programs' => $of(ActivityDeletion::PROGRAM), 'sites' => $of(ActivityDeletion::SITE)];
    }
}
