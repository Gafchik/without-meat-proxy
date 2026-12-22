<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('link_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('about', 200)->nullable();
            $table->boolean('is_public')->default(false);
            // sha256 of the key that lets the same chat reconnect under its name
            $table->string('key_hash', 64);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });

        // A thread has two sides. A side always has an owner; its session can be
        // empty (nobody has picked the thread up yet) and can change (move_thread).
        Schema::create('threads', function (Blueprint $table) {
            $table->id();
            $table->string('subject', 200)->nullable();
            $table->string('status', 20)->default('open');
            $table->foreignId('waiting_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('auto_streak')->default(0);
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('from_session_id')->nullable()->constrained('link_sessions')->nullOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_session_id')->nullable()->constrained('link_sessions')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_user_id')->constrained('users')->cascadeOnDelete();
            // Kept as text so history stays readable after a session is renamed or removed
            $table->string('sender_label', 90);
            $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_session_id')->nullable()->constrained('link_sessions')->nullOnDelete();
            $table->text('body');
            $table->jsonb('meta')->nullable();
            $table->boolean('from_human')->default(false);
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('acked_at')->nullable();
            $table->timestamps();
            $table->index(['recipient_session_id', 'acked_at']);
            $table->index(['recipient_user_id', 'acked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('threads');
        Schema::dropIfExists('link_sessions');
    }
};
