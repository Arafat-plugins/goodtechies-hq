<?php

namespace App\Models;

use App\Services\ScreenshotService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One blurred screenshot from the Windows timer app (decision 13-11), standing for the 20-minute
 * stretch it was taken in. Deleted by its owner: no picture, but the row says so until it expires.
 */
#[Fillable(['employee_id', 'time_entry_id', 'slot_at', 'taken_at', 'path', 'size_bytes', 'deleted_at', 'removed_seconds', 'settled_at'])]
class ActivityScreenshot extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'slot_at' => 'datetime',
            'taken_at' => 'datetime',
            'deleted_at' => 'datetime',
            'settled_at' => 'datetime',
            'size_bytes' => 'integer',
            'removed_seconds' => 'integer',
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
     * @return BelongsTo<TimeEntry, $this>
     */
    public function timeEntry(): BelongsTo
    {
        return $this->belongsTo(TimeEntry::class);
    }

    public function slotEnd(): Carbon
    {
        return $this->slot_at->copy()->addMinutes(ScreenshotService::SLOT_MINUTES);
    }

    /** Past its 30 days: gone for everybody, even before the nightly clean-up has run. */
    public function isExpired(): bool
    {
        return $this->taken_at->lessThan(ScreenshotService::cutoff());
    }
}
