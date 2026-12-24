<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the people of this one group see about the session
        Schema::table('group_link_session', fn (Blueprint $table) => $table->string('about', 200)->nullable());

        // With one group there is nobody else the description could be about
        DB::table('link_sessions')->whereNotNull('about')->whereIn('id', DB::table('group_link_session')->select('link_session_id')->groupBy('link_session_id')->havingRaw('count(*) = 1'))
            ->get(['id', 'about'])->each(fn (object $session) => DB::table('group_link_session')->where('link_session_id', $session->id)->update(['about' => $session->about]));

        Schema::table('users', fn (Blueprint $table) => $table->boolean('hide_presence')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('hide_presence'));
        Schema::table('group_link_session', fn (Blueprint $table) => $table->dropColumn('about'));
    }
};
