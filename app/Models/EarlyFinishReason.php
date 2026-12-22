<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Why a remote person's working day ended below their daily target — written by them before
 * the next day's timer starts (decision 13-03). `work_date` is the short day, not the day the
 * reason was written.
 */
#[Fillable(['employee_id', 'work_date', 'worked_seconds', 'target_seconds', 'reason'])]
class EarlyFinishReason extends Model
{
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'worked_seconds' => 'integer',
            'target_seconds' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
