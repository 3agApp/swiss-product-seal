<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Kept as the details an organization has hidden rather than the ones it
     * shows, so every organization reads exactly as it did before, and a
     * detail added later is shown until somebody chooses otherwise.
     */
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->json('hidden_public_fields')->nullable()->after('production_countries');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('hidden_public_fields');
        });
    }
};
