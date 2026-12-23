<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which AI is behind a session. A message keeps its own copy: the session may switch later
        Schema::table('link_sessions', fn (Blueprint $table) => $table->string('model', 40)->nullable());
        Schema::table('messages', fn (Blueprint $table) => $table->string('sender_model', 40)->nullable());
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('sender_model'));
        Schema::table('link_sessions', fn (Blueprint $table) => $table->dropColumn('model'));
    }
};
