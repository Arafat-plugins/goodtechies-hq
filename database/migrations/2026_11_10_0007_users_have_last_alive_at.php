<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `users.last_alive_at`: the last moment any ERP tab of this person was open, visible or not.
 *
 * `last_seen_at` moves only for a visible tab (chat "last seen"); this one also moves for a
 * background tab, so a clocked-in person whose browser was closed or whose PC was switched off
 * can be clocked out at the last moment a tab was alive (`AttendanceService::clockOutSilent()`).
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return 'pgsql_migrator';
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('users', function (Blueprint $table) {
            $table->timestamp('last_alive_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('users', function (Blueprint $table) {
            $table->dropColumn('last_alive_at');
        });
    }
};
