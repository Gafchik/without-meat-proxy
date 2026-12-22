<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->string('kind', 20)->default('message');
            // A question to everyone is one "poll" thread that collects the answers
            // plus a "question" thread per recipient pointing back to it
            $table->foreignId('poll_thread_id')->nullable()->index()->constrained('threads')->cascadeOnDelete();
            $table->timestamp('closes_at')->nullable();
        });

        Schema::table('messages', function (Blueprint $table) {
            // Which side of the thread wrote it: "from" or "to"
            $table->string('side', 4)->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            // The "russian" configuration stems Russian words and, for Latin ones, English
            DB::statement("CREATE INDEX messages_body_search ON messages USING gin (to_tsvector('russian', body))");
        }
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('DROP INDEX messages_body_search');
            }
            $table->dropColumn('side');
        });
        Schema::table('threads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('poll_thread_id');
            $table->dropColumn(['kind', 'closes_at']);
        });
    }
};
