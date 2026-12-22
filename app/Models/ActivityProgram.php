<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Seconds a PROGRAM was in front within one minute of a time entry — reported by the Windows
 * timer app (December 2026 issue list, phase 4). The program's name only: never a window title,
 * a file name or a path.
 */
#[Fillable(['time_entry_id', 'minute_at', 'program', 'seconds'])]
class ActivityProgram extends Model
{
    protected function casts(): array
    {
        return [
            'minute_at' => 'datetime',
            'seconds' => 'integer',
        ];
    }

    public function timeEntry(): BelongsTo
    {
        return $this->belongsTo(TimeEntry::class);
    }
}
