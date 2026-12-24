<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One program or website a person deleted from their own day, without its name (decision 13-13).
 */
#[Fillable(['employee_id', 'work_date', 'kind', 'seconds'])]
class ActivityDeletion extends Model
{
    public const PROGRAM = 'program';

    public const SITE = 'site';

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'seconds' => 'integer',
        ];
    }
}
