<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A program or website a person deleted from their own activity day (decision 13-13): that
     * something was, of which kind, and how long it had. Never its name — deleting it is the point.
     */
    public function up(): void
    {
        Schema::create('activity_deletions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('work_date');
            $table->string('kind', 10);
            $table->unsignedInteger('seconds');
            $table->timestamps();

            $table->index(['employee_id', 'work_date']);
        });

        DB::statement("alter table activity_deletions add constraint activity_deletions_kind_check check (kind in ('program','site'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_deletions');
    }
};
