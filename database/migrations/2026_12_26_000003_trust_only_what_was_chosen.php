<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The level is empty until a person has chosen one, so that the default of the server can change for the rest. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', fn (Blueprint $table) => $table->string('trust', 10)->nullable()->default(null)->change());

        if (! config('nomeat.hands_free')) {
            return;
        }

        // The journal knows who has really chosen; the other levels were filled in by the server
        $chosen = DB::table('security_events')->where('kind', 'trust_changed')->get(['user_id', 'detail'])
            ->mapWithKeys(fn (object $event) => [$event->user_id.'/'.(json_decode($event->detail, true)['person'] ?? '') => true]);
        $handles = DB::table('users')->pluck('handle', 'id');

        foreach (DB::table('contacts')->get() as $contact) {
            if (! isset($chosen["{$contact->user_id}/{$handles[$contact->contact_id]}"])) {
                DB::table('contacts')->where('id', $contact->id)->update(['trust' => null]);
            }
        }
    }

    public function down(): void
    {
        DB::table('contacts')->whereNull('trust')->update(['trust' => 'new']);
        Schema::table('contacts', fn (Blueprint $table) => $table->string('trust', 10)->default('new')->change());
    }
};
