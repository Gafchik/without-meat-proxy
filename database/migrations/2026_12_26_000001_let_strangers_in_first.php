<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set once the person let the other one in. Until then what the other one writes first waits
        Schema::table('contacts', fn (Blueprint $table) => $table->timestamp('admitted_at')->nullable());
        Schema::table('threads', fn (Blueprint $table) => $table->timestamp('held_at')->nullable());
        Schema::table('messages', fn (Blueprint $table) => $table->timestamp('held_at')->nullable());

        // Whoever has already answered somebody is not asked about them again
        $answered = DB::table('messages')->join('threads', 'threads.id', '=', 'messages.thread_id')
            ->whereColumn('sender_user_id', '!=', 'recipient_user_id')->whereNotIn('threads.kind', ['poll', 'answer'])
            ->distinct()->get(['sender_user_id', 'recipient_user_id']);

        foreach ($answered as $pair) {
            $known = ['user_id' => $pair->sender_user_id, 'contact_id' => $pair->recipient_user_id];
            DB::table('contacts')->insertOrIgnore([...$known, 'trust' => 'new', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('contacts')->where($known)->update(['admitted_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('held_at'));
        Schema::table('threads', fn (Blueprint $table) => $table->dropColumn('held_at'));
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('admitted_at'));
    }
};
