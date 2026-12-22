<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The remote timer becomes ONE main work timer (December 2026, decision 13-03).
     *
     * *"time tracker a shudhu time tracking hobe … main timer on ache and jekono task a time
     * tracker on korle kothokhon oita korse oita thakbe"*.
     *
     * - `time_entries.task_id` / `project_id` become nullable. A remote person's day is still
     *   one open entry at a time (the index `time_entries_one_open_per_employee` is untouched),
     *   but a stretch with no task chosen is now a row with no task: GENERAL WORK. Pressing ▶ on
     *   a task switches the open row to that task (stop + start, as before) and stopping the
     *   task switches it back to general work — so the hours never stop counting, and every
     *   task's time still carries its project for hourly billing. Two rows still need a task:
     *   a hand-written (manual) entry, and an office task-timer breakdown row.
     * - `time_entry_breaks`: every pause of an entry, with WHY. A person on a break says lunch,
     *   prayer, rest, personal or other (with a note); a pause the system makes (idle) says
     *   `auto`. Pauses were already taken out of the hours (`paused_seconds`); this is the
     *   record of them an Admin reads.
     * - `early_finish_reasons`: a remote person whose last working day ended below their daily
     *   target writes why before the next day's timer starts. One per person per day.
     */
    public function up(): void
    {
        DB::statement('alter table time_entries alter column task_id drop not null');
        DB::statement('alter table time_entries alter column project_id drop not null');
        DB::statement(<<<'SQL'
            alter table time_entries add constraint time_entries_task_unless_general_work
            check (task_id is not null or (entry_type = 'auto' and counts_toward_hours))
        SQL);
        DB::statement(<<<'SQL'
            alter table time_entries add constraint time_entries_project_follows_task
            check (task_id is not null or project_id is null)
        SQL);

        Schema::create('time_entry_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('time_entry_id')->constrained('time_entries')->cascadeOnDelete();
            // Denormalised from the entry for "this person's breaks on this day" without a join.
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->timestampTz('started_at');
            // Null while the break is going on.
            $table->timestampTz('ended_at')->nullable();
            // lunch | prayer | rest | personal | other | auto — null when an older client paused
            // without saying (the Chrome extension before 0.2.0).
            $table->string('reason', 20)->nullable();
            $table->string('note', 200)->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'started_at']);
        });

        DB::statement(<<<'SQL'
            alter table time_entry_breaks add constraint time_entry_breaks_reason_check
            check (reason is null or reason in ('lunch','prayer','rest','personal','other','auto'))
        SQL);
        DB::statement('alter table time_entry_breaks add constraint time_entry_breaks_end_after_start check (ended_at is null or ended_at >= started_at)');
        DB::statement('create unique index time_entry_breaks_one_open_per_entry on time_entry_breaks (time_entry_id) where ended_at is null');

        Schema::create('early_finish_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            // The day that finished early — not the day the reason was written.
            $table->date('work_date');
            $table->unsignedInteger('worked_seconds');
            $table->unsignedInteger('target_seconds');
            $table->string('reason', 500);
            $table->timestamps();

            $table->unique(['employee_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('early_finish_reasons');
        Schema::dropIfExists('time_entry_breaks');

        // General-work rows have nowhere to go in the old shape.
        DB::statement('delete from time_entries where task_id is null');
        DB::statement('alter table time_entries drop constraint if exists time_entries_project_follows_task');
        DB::statement('alter table time_entries drop constraint if exists time_entries_task_unless_general_work');
        DB::statement('alter table time_entries alter column project_id set not null');
        DB::statement('alter table time_entries alter column task_id set not null');
    }
};
