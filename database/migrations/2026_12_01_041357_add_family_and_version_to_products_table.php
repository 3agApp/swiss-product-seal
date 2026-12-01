<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Both nullable: a product that never had a second version belongs to
     * no family and carries no label, and reads exactly as it did before.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('product_family_id')->nullable()->after('organization_id')->constrained()->nullOnDelete();
            $table->string('version_label')->nullable()->after('name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_family_id');
            $table->dropColumn('version_label');
        });
    }
};
