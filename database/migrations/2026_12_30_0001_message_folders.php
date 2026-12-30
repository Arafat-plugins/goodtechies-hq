<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Folders for message groups (decision 13-19): a name and an icon that groups sit in, and
     * folders inside folders. A folder grants nothing: who reads a group is still its member list.
     */
    public function up(): void
    {
        Schema::create('message_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->index()->constrained('message_folders')->nullOnDelete();
            $table->string('name', 80);
            $table->string('icon', 40)->nullable();
            $table->foreignId('created_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('folder_id')->nullable()->index()->constrained('message_folders')->nullOnDelete();
        });

        DB::statement("alter table conversations add constraint conversations_folder_is_for_groups check (folder_id is null or type = 'group')");
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('folder_id');
        });

        Schema::dropIfExists('message_folders');
    }
};
