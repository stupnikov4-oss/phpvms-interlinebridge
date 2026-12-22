<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Interline Bridge 1.0.3: freight our airline took on the Bridge's own page.
 *
 * A pilot may claim a piece by hand on the Bridge (its crew page), or deliver it there. The Bridge counts that
 * piece as freight of our airline, so the lists of the module show it too - as a lot "by hand":
 *
 * by_hand      1 - the site did not claim this piece; it learnt of it from the Bridge (what we carry, what we
 *              delivered). The site never gives such a piece back and never delivers it: that stays with whoever
 *              took it. user_id and flight_id are empty;
 * hand_pilot   the pilot ID as it was typed on the Bridge when the piece was claimed, if the Bridge says it;
 * hand_flight  the flight as it was typed there, if the Bridge says it.
 *
 * The lots the site claims itself keep by_hand 0 and both texts empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ib_lots')) {
            return;
        }
        $add = [];
        foreach (['by_hand', 'hand_pilot', 'hand_flight'] as $c) {
            if (!Schema::hasColumn('ib_lots', $c)) {
                $add[] = $c;
            }
        }
        if (!$add) {
            return;
        }
        Schema::table('ib_lots', function (Blueprint $table) use ($add) {
            if (in_array('by_hand', $add, true)) {
                $table->boolean('by_hand')->default(false);
            }
            if (in_array('hand_pilot', $add, true)) {
                $table->string('hand_pilot', 40)->nullable();
            }
            if (in_array('hand_flight', $add, true)) {
                $table->string('hand_flight', 40)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ib_lots')) {
            return;
        }
        $drop = array_values(array_filter(['by_hand', 'hand_pilot', 'hand_flight'], fn ($c) => Schema::hasColumn('ib_lots', $c)));
        if ($drop) {
            Schema::table('ib_lots', function (Blueprint $table) use ($drop) {
                $table->dropColumn($drop);
            });
        }
    }
};
