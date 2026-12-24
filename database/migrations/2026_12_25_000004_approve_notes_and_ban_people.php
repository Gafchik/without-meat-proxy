<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Until the creator of the group agrees, a note is only shown on the page and no AI gets it
        Schema::table('notes', fn (Blueprint $table) => $table->timestamp('approved_at')->nullable());
        DB::table('notes')->update(['approved_at' => now()]);

        Schema::create('group_bans', function (Blueprint $table) {
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->primary(['group_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_bans');
        Schema::table('notes', fn (Blueprint $table) => $table->dropColumn('approved_at'));
    }
};
