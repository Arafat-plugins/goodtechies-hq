<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Windows timer app (December 2026 issue list, phase 4; decision 13-01).
     *
     * - `activity_programs`: seconds per PROGRAM within one minute of a time entry — the program's
     *   name only ("Microsoft Word", "Zoom"), never a window title, a file name or a path. It sits
     *   beside `activity_sites` (the extension's website domains), so the two clients can run
     *   together: the extension names the websites, the desktop app names the programs.
     * - `desktop` joins `extension` and `web` as a source of minute samples and of a time entry's
     *   activity, and as a kind of paired device.
     */
    public function up(): void
    {
        Schema::create('activity_programs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('time_entry_id')->constrained('time_entries')->cascadeOnDelete();
            $table->timestampTz('minute_at');
            $table->string('program', 80);
            $table->unsignedSmallInteger('seconds');
            $table->timestamps();

            $table->unique(['time_entry_id', 'minute_at', 'program']);
            $table->index('minute_at');
        });

        DB::statement('alter table activity_programs add constraint activity_programs_seconds_check check (seconds between 0 and 60)');
        DB::statement("alter table activity_programs add constraint activity_programs_program_check check (program <> '')");

        DB::statement('alter table activity_samples drop constraint if exists activity_samples_source_check');
        DB::statement("alter table activity_samples add constraint activity_samples_source_check check (source in ('extension','web','desktop'))");

        DB::statement('alter table time_entries drop constraint if exists time_entries_activity_source_check');
        DB::statement("alter table time_entries add constraint time_entries_activity_source_check check (activity_source is null or activity_source in ('extension','web','desktop'))");

        DB::statement('alter table devices drop constraint if exists devices_kind_check');
        DB::statement("alter table devices add constraint devices_kind_check check (kind in ('extension','desktop'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_programs');

        DB::statement("update activity_samples set source = 'extension' where source = 'desktop'");
        DB::statement('alter table activity_samples drop constraint if exists activity_samples_source_check');
        DB::statement("alter table activity_samples add constraint activity_samples_source_check check (source in ('extension','web'))");

        DB::statement("update time_entries set activity_source = 'extension' where activity_source = 'desktop'");
        DB::statement('alter table time_entries drop constraint if exists time_entries_activity_source_check');
        DB::statement("alter table time_entries add constraint time_entries_activity_source_check check (activity_source is null or activity_source in ('extension','web'))");

        DB::statement("update devices set kind = 'extension' where kind = 'desktop'");
        DB::statement('alter table devices drop constraint if exists devices_kind_check');
        DB::statement("alter table devices add constraint devices_kind_check check (kind in ('extension'))");
    }
};
