<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the people of this one group see about the session
        Schema::table('group_link_session', fn (Blueprint $table) => $table->string('about', 200)->nullable());
        Schema::table('users', fn (Blueprint $table) => $table->boolean('hide_presence')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('hide_presence'));
        Schema::table('group_link_session', fn (Blueprint $table) => $table->dropColumn('about'));
    }
};
