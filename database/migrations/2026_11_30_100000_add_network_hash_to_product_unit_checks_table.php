<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The network a check came from, kept the same way as the device: a
     * keyed hash of the address's prefix, never the address. Enough to
     * tell "same network" from "another network" and nothing more. Checks
     * made before this column have none, and read as "network unknown".
     */
    public function up(): void
    {
        Schema::table('product_unit_checks', function (Blueprint $table) {
            $table->char('network_hash', 64)->nullable()->after('device_hash');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_unit_checks', function (Blueprint $table) {
            $table->dropColumn('network_hash');
        });
    }
};
