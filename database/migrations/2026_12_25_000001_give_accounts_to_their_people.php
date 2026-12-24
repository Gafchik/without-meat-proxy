<?php

use App\Nomeat\Names;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Set once the person has come in themselves. From then on nobody else manages the account
            $table->timestamp('claimed_at')->nullable();
            // The handle with look-alike letters made equal, so nobody can pass for somebody else
            $table->string('skeleton', 80)->nullable()->index();
            $table->text('two_factor_secret')->nullable();
            $table->text('recovery_codes')->nullable();
            // The person deleted the account; the row stays, because threads of others point to it
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('ip', 45)->nullable();
            $table->string('agent', 120)->nullable();
            // Groups the key is limited to. Empty: everything its person has
            $table->jsonb('group_ids')->nullable();
        });

        Schema::table('link_sessions', function (Blueprint $table) {
            // The key the chat connected with. No foreign key: a session has to notice that its key is gone
            $table->unsignedBigInteger('token_id')->nullable()->index();
        });

        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);
            $table->jsonb('detail')->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['user_id', 'id']);
        });

        foreach (DB::table('users')->get(['id', 'handle', 'password']) as $user) {
            DB::table('users')->where('id', $user->id)->update([
                'skeleton' => Names::skeleton($user->handle),
                'claimed_at' => $this->hasComeIn($user) ? now() : null,
            ]);
        }
    }

    private function hasComeIn(object $user): bool
    {
        return $user->password !== null
            || DB::table('link_sessions')->where('user_id', $user->id)->exists()
            || DB::table('messages')->where('sender_user_id', $user->id)->exists()
            || DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->whereNotNull('last_used_at')->exists();
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
        Schema::table('link_sessions', function (Blueprint $table) {
            $table->dropIndex(['token_id']);
            $table->dropColumn('token_id');
        });
        Schema::table('personal_access_tokens', fn (Blueprint $table) => $table->dropColumn(['ip', 'agent', 'group_ids']));
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['skeleton']);
            $table->dropColumn(['claimed_at', 'skeleton', 'two_factor_secret', 'recovery_codes', 'deleted_at']);
        });
    }
};
