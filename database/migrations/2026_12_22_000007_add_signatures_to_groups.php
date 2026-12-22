<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How a person is called in this group. Empty: by their general name
        Schema::table('group_user', fn (Blueprint $table) => $table->string('signature', 60)->nullable());
    }

    public function down(): void
    {
        Schema::table('group_user', fn (Blueprint $table) => $table->dropColumn('signature'));
    }
};
