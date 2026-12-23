<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Time added afterwards may be general work too (decision 13-05): somebody who forgot the main
     * timer adds the hours, not a task. Still never an office breakdown row — that one IS a task.
     */
    public function up(): void
    {
        DB::statement('alter table time_entries drop constraint if exists time_entries_task_unless_general_work');
        DB::statement('alter table time_entries add constraint time_entries_task_unless_general_work check (task_id is not null or counts_toward_hours)');
    }

    public function down(): void
    {
        DB::statement('alter table time_entries drop constraint if exists time_entries_task_unless_general_work');
        // `not valid`: rows already added keep their hours; only new ones meet the old rule.
        DB::statement("alter table time_entries add constraint time_entries_task_unless_general_work check (task_id is not null or (entry_type = 'auto' and counts_toward_hours)) not valid");
    }
};
