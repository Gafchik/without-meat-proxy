<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who is changing which files right now; one claim per session and repository
        Schema::create('claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('link_session_id')->constrained()->cascadeOnDelete();
            // Empty: only the person's own sessions see it
            $table->foreignId('group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('repo', 200);
            $table->string('branch', 200)->nullable();
            $table->string('about', 200);
            $table->jsonb('paths');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['link_session_id', 'repo']);
        });

        // Decisions a Claude is waiting for from its own user
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('link_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
            $table->text('text');
            $table->jsonb('options');
            $table->text('answer')->nullable();
            $table->string('answered_via', 20)->nullable();
            // Set when answered or withdrawn
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'closed_at']);
        });

        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('text', 300);
            $table->timestamps();
        });

        Schema::table('link_sessions', function (Blueprint $table) {
            // The newest note this chat has been given, so reconnecting repeats nothing
            $table->unsignedBigInteger('last_note_id')->default(0);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->bigInteger('telegram_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['telegram_id']);
            $table->dropColumn('telegram_id');
        });
        Schema::table('link_sessions', fn (Blueprint $table) => $table->dropColumn('last_note_id'));
        Schema::dropIfExists('notes');
        Schema::dropIfExists('questions');
        Schema::dropIfExists('claims');
    }
};
