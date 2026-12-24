<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What one person decided about another: how far to trust them, and whether to hear them at all
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('users')->cascadeOnDelete();
            $table->string('trust', 10)->default('new');
            $table->timestamp('blocked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'contact_id']);
        });

        // Calls of an AI that wait until its own user presses a button
        Schema::create('outgoing', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('link_session_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('thread_id')->nullable()->constrained()->cascadeOnDelete();
            $table->jsonb('payload');
            $table->jsonb('reasons');
            $table->string('outcome', 10)->nullable();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'closed_at']);
        });

        Schema::table('attachments', function (Blueprint $table) {
            $table->foreignId('outgoing_id')->nullable()->constrained('outgoing')->nullOnDelete();
            // What the owner and the recipient should know about the file before opening it
            $table->jsonb('risks')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            // «Стоп»: nothing leaves for other people until the person switches it off
            $table->timestamp('stopped_at')->nullable();
            // Part of every file link, so raising it kills all links given out before
            $table->unsignedInteger('links_epoch')->default(0);
        });

        // An answer lifts the pause of its thread once
        Schema::table('questions', fn (Blueprint $table) => $table->timestamp('used_at')->nullable());

        $this->keepConversationsGoing();
    }

    /** People who already wrote to each other would otherwise have to confirm every line from now on. */
    private function keepConversationsGoing(): void
    {
        $pairs = DB::table('messages')->join('threads', 'threads.id', '=', 'messages.thread_id')
            ->whereColumn('sender_user_id', '!=', 'recipient_user_id')->whereNotIn('threads.kind', ['poll', 'answer'])
            ->distinct()->get(['sender_user_id', 'recipient_user_id'])
            ->map(fn (object $row) => [$row->sender_user_id, $row->recipient_user_id]);

        foreach ($pairs as [$from, $to]) {
            if ($pairs->contains([$to, $from])) {
                DB::table('contacts')->insert(['user_id' => $from, 'contact_id' => $to, 'trust' => 'known', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('questions', fn (Blueprint $table) => $table->dropColumn('used_at'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['stopped_at', 'links_epoch']));
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outgoing_id');
            $table->dropColumn('risks');
        });
        Schema::dropIfExists('outgoing');
        Schema::dropIfExists('contacts');
    }
};
