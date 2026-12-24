<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->timestamp('recalled_at')->nullable());
        // Threads of the group are deleted this many days after their last message. Empty: never
        Schema::table('groups', fn (Blueprint $table) => $table->unsignedInteger('keep_days')->nullable());
    }

    public function down(): void
    {
        Schema::table('groups', fn (Blueprint $table) => $table->dropColumn('keep_days'));
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('recalled_at'));
    }
};
