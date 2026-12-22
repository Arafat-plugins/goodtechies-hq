<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One pause of a time entry, and why (decision 13-03). Written by `TimerService::pause()` and
 * closed by `resume()` / `stop()`; `reason` is a `BreakReason` value, `auto` when the system
 * paused (idle), null when an older client paused without saying.
 */
#[Fillable(['time_entry_id', 'employee_id', 'started_at', 'ended_at', 'reason', 'note'])]
class TimeEntryBreak extends Model
{
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function timeEntry(): BelongsTo
    {
        return $this->belongsTo(TimeEntry::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
