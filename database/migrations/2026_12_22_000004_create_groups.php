<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Only for the web panel; Claude signs in with a token
            $table->string('password')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->rememberToken();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            // No password: anyone on this server may join
            $table->string('password')->nullable();
            // Unlisted groups are never mentioned to people outside them
            $table->boolean('listed')->default(true);
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // People join once; their sessions then enter without a password
        Schema::create('group_user', function (Blueprint $table) {
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['group_id', 'user_id']);
        });

        Schema::create('group_link_session', function (Blueprint $table) {
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('link_session_id')->constrained()->cascadeOnDelete();
            $table->primary(['group_id', 'link_session_id']);
        });

        Schema::table('threads', function (Blueprint $table) {
            // Empty for threads between sessions of the same person
            $table->foreignId('group_id')->nullable()->index()->constrained()->nullOnDelete();
        });

        $this->keepExistingPeopleConnected();

        Schema::table('link_sessions', fn (Blueprint $table) => $table->dropColumn('is_public'));
    }

    /** Until now everybody could write to everybody, so they all get one open group. */
    private function keepExistingPeopleConnected(): void
    {
        if (DB::table('users')->count() < 2) {
            return;
        }

        $group = DB::table('groups')->insertGetId(['name' => 'main', 'created_at' => now(), 'updated_at' => now()]);

        foreach (DB::table('users')->pluck('id') as $id) {
            DB::table('group_user')->insert(['group_id' => $group, 'user_id' => $id]);
        }

        foreach (DB::table('link_sessions')->where('is_public', true)->pluck('id') as $id) {
            DB::table('group_link_session')->insert(['group_id' => $group, 'link_session_id' => $id]);
        }

        DB::table('threads')->whereColumn('from_user_id', '!=', 'to_user_id')->update(['group_id' => $group]);
    }

    public function down(): void
    {
        Schema::table('link_sessions', fn (Blueprint $table) => $table->boolean('is_public')->default(false));
        Schema::table('threads', fn (Blueprint $table) => $table->dropConstrainedForeignId('group_id'));
        Schema::dropIfExists('group_link_session');
        Schema::dropIfExists('group_user');
        Schema::dropIfExists('groups');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invited_by');
            $table->dropColumn(['password', 'is_admin', 'remember_token']);
        });
    }
};
