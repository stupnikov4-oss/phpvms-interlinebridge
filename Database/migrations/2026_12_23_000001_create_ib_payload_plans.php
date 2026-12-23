<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\InterlineBridge\Support\Meta;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(Meta::PAYLOAD_PLANS)) {
            Schema::create(Meta::PAYLOAD_PLANS, function (Blueprint $table) {
                $table->unsignedBigInteger('bid_id')->primary();
                $table->string('ofp_id', 50)->unique();
                $table->unsignedInteger('user_id');
                $table->string('flight_id', 36);
                $table->unsignedInteger('aircraft_id');
                $table->string('state', 12);
                $table->text('load');
                $table->string('pirep_id', 36)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasColumn(Meta::TABLE, 'payload_bid_id')) {
            Schema::table(Meta::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('payload_bid_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table(Meta::TABLE, function (Blueprint $table) {
            $table->dropIndex(['payload_bid_id']);
            $table->dropColumn('payload_bid_id');
        });
        Schema::dropIfExists(Meta::PAYLOAD_PLANS);
    }
};
