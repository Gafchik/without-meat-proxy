<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The creator always may; here are the members they allowed to
        Schema::table('group_user', fn (Blueprint $table) => $table->boolean('can_invite')->default(false));
    }

    public function down(): void
    {
        Schema::table('group_user', fn (Blueprint $table) => $table->dropColumn('can_invite'));
    }
};
