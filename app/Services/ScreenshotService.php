<?php

namespace App\Services;

use App\Models\ActivityScreenshot;
use App\Models\Device;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\AuditEvent;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Screenshots from the Windows timer app (decision 13-11). The rules the client agreed to:
 * only while the timer runs; about three an hour; the person is told first and each time; the
 * Admin and the person alone see them; the person may delete one, with its time; blurred before
 * they leave the computer; gone after 30 days.
 *
 * The server keeps every rule it can by itself: the switch, the notice, the running timer, one
 * picture per 20 minutes, and a size no readable screen fits in (`StoreScreenshotRequest`).
 */
class ScreenshotService
{
    public const SLOT_MINUTES = 20;

    public const RETENTION_DAYS = 30;

    private const DIRECTORY = 'screenshots';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly TimerService $timer,
        private readonly AuditLogger $audit,
    ) {}

    public static function cutoff(): Carbon
    {
        return Carbon::now()->subDays(self::RETENTION_DAYS);
    }

    public function enabled(): bool
    {
        return (bool) $this->settings->get('screenshots_enabled');
    }

    /** The paired computer this request comes from, or null for a browser session. */
    public function deviceOf(User $user): ?Device
    {
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken
            ? Device::query()->active()->where('token_id', $token->getKey())->first()
            : null;
    }

    /**
     * What the timer app needs to know, inside its state.
     *
     * @return array{enabled: bool, slot_minutes: int, notice_seen: bool}
     */
    public function stateFor(User $user): array
    {
        $enabled = $this->enabled();

        return [
            'enabled' => $enabled,
            'slot_minutes' => self::SLOT_MINUTES,
            'notice_seen' => $enabled && $this->deviceOf($user)?->screenshots_notice_at !== null,
        ];
    }

    public function noticeSeen(Device $device): void
    {
        if ($device->screenshots_notice_at === null) {
            $device->forceFill(['screenshots_notice_at' => Carbon::now()])->save();
        }
    }

    /**
     * Keep one picture of a running entry, taken now: the server's clock says when, never the
     * client. The stretch already has one (or had one its owner deleted): nothing is kept.
     */
    public function store(TimeEntry $entry, UploadedFile $image): ?ActivityScreenshot
    {
        $now = Carbon::now();
        $slot = $now->copy()->startOfHour()->addMinutes(intdiv($now->minute, self::SLOT_MINUTES) * self::SLOT_MINUTES);

        $taken = ActivityScreenshot::query()
            ->where('employee_id', $entry->employee_id)
            ->where('slot_at', $slot)
            ->exists();

        if ($taken) {
            return null;
        }

        $path = $image->storeAs(self::DIRECTORY.'/'.$entry->employee_id, Str::uuid().'.jpg', 'local');

        if ($path === false) {
            throw new \RuntimeException('The screenshot could not be written.');
        }

        try {
            return DB::transaction(fn (): ActivityScreenshot => ActivityScreenshot::query()->create([
                'employee_id' => $entry->employee_id,
                'time_entry_id' => $entry->getKey(),
                'slot_at' => $slot,
                'taken_at' => $now,
                'path' => $path,
                'size_bytes' => (int) $image->getSize(),
            ]));
        } catch (\Throwable $e) {
            $this->disk()->delete($path);

            if ($e instanceof UniqueConstraintViolationException) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * The owner deletes a picture: the bytes go, and so does the work time of its 20 minutes.
     * Returns the seconds taken off. Deleting it twice changes nothing.
     */
    public function delete(ActivityScreenshot $screenshot, User $actor): int
    {
        $path = null;

        $removed = DB::transaction(function () use ($screenshot, $actor, &$path): int {
            $row = ActivityScreenshot::query()->with(['employee', 'timeEntry'])->lockForUpdate()->findOrFail($screenshot->getKey());

            if ($row->deleted_at !== null) {
                return (int) $row->removed_seconds;
            }

            $path = $row->path;
            $removed = $this->timer->removeStretch($row->employee, $row->slot_at, $row->slotEnd());

            $now = Carbon::now();
            $row->forceFill([
                'path' => null,
                'deleted_at' => $now,
                'removed_seconds' => $removed,
                'settled_at' => $now->greaterThanOrEqualTo($row->slotEnd()) ? $now : null,
            ])->save();

            $this->audit->record(AuditEvent::ScreenshotDeleted, $row->timeEntry, null, [
                'taken_at' => $row->taken_at->toIso8601String(),
                'from' => $row->slot_at->toIso8601String(),
                'to' => $row->slotEnd()->toIso8601String(),
                'removed_seconds' => $removed,
            ], $actor);

            return $removed;
        });

        if ($path !== null) {
            $this->disk()->delete($path);
        }

        return $removed;
    }

    /**
     * Every minute: a picture deleted before its 20 minutes were over takes the rest of them too.
     * Otherwise deleting each one the moment it is taken would be work time with no picture.
     */
    public function settle(): int
    {
        $settled = 0;

        $ids = ActivityScreenshot::query()
            ->whereNotNull('deleted_at')
            ->whereNull('settled_at')
            ->where('slot_at', '<=', Carbon::now()->subMinutes(self::SLOT_MINUTES))
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$settled): void {
                $row = ActivityScreenshot::query()->with('employee')->lockForUpdate()->find($id);

                if ($row === null || $row->settled_at !== null) {
                    return;
                }

                $rest = $this->timer->removeStretch($row->employee, $row->deleted_at, $row->slotEnd());
                $row->forceFill(['removed_seconds' => (int) $row->removed_seconds + $rest, 'settled_at' => Carbon::now()])->save();
                $settled++;
            });
        }

        return $settled;
    }

    /** The bytes, or null when they are deleted, expired or missing. */
    public function contents(ActivityScreenshot $screenshot): ?string
    {
        if ($screenshot->path === null || $screenshot->isExpired()) {
            return null;
        }

        return $this->disk()->get($screenshot->path);
    }

    /**
     * One person's day for the activity page. Null for anybody who may not see the pictures.
     *
     * @return array<string, mixed>|null
     */
    public function forDay(User $viewer, Employee $employee, Carbon $date): ?array
    {
        if (Gate::forUser($viewer)->denies('viewOf', [ActivityScreenshot::class, $employee])) {
            return null;
        }

        $seen = Device::query()->active()->where('user_id', $employee->user_id)->max('screenshots_notice_at');

        return [
            'enabled' => $this->enabled(),
            'keep_days' => self::RETENTION_DAYS,
            'notice_seen' => $seen !== null,
            'can_delete' => (int) $viewer->employee?->getKey() === (int) $employee->getKey(),
            'items' => ActivityScreenshot::query()
                ->where('employee_id', $employee->getKey())
                ->where('taken_at', '>=', self::cutoff())
                ->whereHas('timeEntry', fn ($query) => $query->whereDate('work_date', $date->toDateString()))
                ->orderBy('taken_at')
                ->get()
                ->map(fn (ActivityScreenshot $shot): array => [
                    'id' => (int) $shot->getKey(),
                    'taken_at' => $shot->taken_at->toIso8601String(),
                    'from' => $shot->slot_at->toIso8601String(),
                    'to' => $shot->slotEnd()->toIso8601String(),
                    'deleted_at' => $shot->deleted_at?->toIso8601String(),
                    'removed_seconds' => (int) $shot->removed_seconds,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Everything past its 30 days: rows, pictures, and any picture whose row went another way
     * (a deleted time entry or employee takes its rows with it, not the files).
     */
    public function prune(): int
    {
        $cutoff = self::cutoff();

        $rows = ActivityScreenshot::query()->where('taken_at', '<', $cutoff)->delete();

        foreach ($this->disk()->allFiles(self::DIRECTORY) as $file) {
            if ($this->disk()->lastModified($file) < $cutoff->getTimestamp()) {
                $this->disk()->delete($file);
            }
        }

        return $rows;
    }

    /** The private disk: never under public/, and served only through the policy. */
    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
