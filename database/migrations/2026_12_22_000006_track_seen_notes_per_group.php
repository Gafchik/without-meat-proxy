<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One number for all groups hid the older notes of a group entered later
        Schema::table('link_sessions', fn (Blueprint $table) => $table->dropColumn('last_note_id'));
        Schema::table('link_sessions', fn (Blueprint $table) => $table->jsonb('notes_seen')->nullable());
    }

    public function down(): void
    {
        Schema::table('link_sessions', fn (Blueprint $table) => $table->dropColumn('notes_seen'));
        Schema::table('link_sessions', fn (Blueprint $table) => $table->unsignedBigInteger('last_note_id')->default(0));
    }
};
