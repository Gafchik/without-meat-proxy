<?php

use App\Nomeat\Authors;
use App\Nomeat\Network;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where a key is used from. What the person has not allowed yet does not work
        Schema::create('key_places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('key_id')->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->string('area', 50);
            $table->string('program', 20);
            $table->string('ip', 45)->nullable();
            $table->string('agent', 120)->nullable();
            $table->timestamp('allowed_at')->nullable();
            $table->timestamps();
            $table->unique(['key_id', 'area', 'program']);
        });

        // The place where a key was used last stays allowed
        foreach (DB::table('personal_access_tokens')->whereNotNull('ip')->get(['id', 'ip', 'agent']) as $key) {
            DB::table('key_places')->insert([
                'key_id' => $key->id, 'area' => Network::area($key->ip), 'program' => app(Authors::class)->program($key->agent) ?? '',
                'ip' => $key->ip, 'agent' => $key->agent, 'allowed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('key_places');
    }
};
