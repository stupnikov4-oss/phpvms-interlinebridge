<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Interline Bridge: the lots.
 *
 * One row is one piece of partner freight the site took from the Interline Bridge for a booking: it waits at one
 * of our gateways on the Bridge, a pilot's booking claims it, the accepted report at its destination delivers it.
 *
 * state  what the Bridge has confirmed: waiting -> claimed -> delivered | released | lost
 *        (waiting - the Claim is sent and not confirmed yet; lost - the piece is ours no more: the Bridge took it
 *        back, another airline carries it, or it left the Bridge);
 * want   what the site has to get the Bridge to do with the piece: claimed, delivered, released; NULL - nothing
 *        to do. A lot whose want is set is the queue: the Bridge is asked again (tries, next_try_at, last_error)
 *        until it answers. There is no other queue;
 * at     the airport where the piece is now; route - the stops still ahead of it, the last one is `dest`;
 * user_id, flight_id  the pilot and the booked flight the piece was claimed for; pirep_id - the last report that
 *        carried it;
 * claimed_at  when the claim began, by the clock of the Bridge; moved_at - since when the piece stands at `at`;
 * seen_at     when the Bridge last showed the piece to the site.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ib_lots')) {
            return;
        }

        Schema::create('ib_lots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('state', 12);
            $table->string('want', 12)->nullable();
            $table->string('shipment_id', 80);
            $table->string('from_va', 8)->nullable();
            $table->string('carrier_va', 8)->nullable();
            $table->string('gateway', 4);
            $table->string('dest', 4);
            $table->string('dest_name', 60)->default('');
            $table->string('what', 120)->default('');
            $table->string('note', 160)->default('');
            $table->string('shc', 40)->default('');
            $table->unsignedInteger('lb')->default(0);
            $table->unsignedInteger('kg')->default(0);
            $table->unsignedInteger('pcs')->default(1);
            $table->string('shipper', 80)->default('');
            $table->string('consignee', 80)->default('');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('flight_id', 36)->nullable();
            $table->string('pirep_id', 36)->nullable();
            $table->string('at', 4)->nullable();
            $table->string('route', 60)->nullable();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->dateTime('next_try_at')->nullable();
            $table->string('last_error', 190)->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('moved_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->timestamps();
            $table->unique('shipment_id', 'ib_lots_shipment_unique');
            $table->index(['user_id', 'state'], 'ib_lots_user_state_index');
            $table->index('state', 'ib_lots_state_index');
            $table->index('want', 'ib_lots_want_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ib_lots');
    }
};
