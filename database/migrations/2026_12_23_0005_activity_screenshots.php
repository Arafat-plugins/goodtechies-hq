<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Screenshots from the Windows timer app (decision 13-11).
     *
     * One row per person per 20-minute stretch (`slot_at`). A picture the person deletes loses its
     * bytes at once; the row stays until it expires, so an Admin sees that one was deleted and how
     * much time went with it. `devices.screenshots_notice_at`: when the person confirmed, on that
     * computer, that screenshots are taken. Without it the server takes none from it.
     */
    public function up(): void
    {
        Schema::create('activity_screenshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('time_entry_id')->index()->constrained('time_entries')->cascadeOnDelete();
            $table->timestampTz('slot_at');
            $table->timestampTz('taken_at')->index();
            $table->string('path', 120)->nullable();
            $table->unsignedInteger('size_bytes');
            $table->timestampTz('deleted_at')->nullable();
            $table->unsignedInteger('removed_seconds')->default(0);
            // Deleted before its 20 minutes were over: when the rest of them was taken off as well.
            $table->timestampTz('settled_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'slot_at']);
        });

        DB::statement('alter table activity_screenshots add constraint activity_screenshots_deleted_has_no_picture check ((deleted_at is null) = (path is not null))');

        Schema::table('devices', function (Blueprint $table) {
            $table->timestampTz('screenshots_notice_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('screenshots_notice_at');
        });

        Schema::dropIfExists('activity_screenshots');
    }
};
