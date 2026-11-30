<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A buyer saying "I never checked this before" about a packet whose
     * serial had been checked from somewhere else. Tied to the check they
     * made, so each check can be reported once and only by whoever made it.
     */
    public function up(): void
    {
        Schema::create('product_unit_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_unit_check_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('message')->nullable();
            $table->string('contact_email')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['product_unit_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_unit_reports');
    }
};
