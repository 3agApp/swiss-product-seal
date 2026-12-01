<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The versions of one product -- the Tigerbox of 2024 and its revision
     * of 2025 -- grouped together. Each version is a product of its own,
     * with its own papers, review and seal, because that is what an
     * authority asks about: the packet in front of them, not the range.
     * The family only says which products are versions of each other, so
     * their papers can be shared and the page can step between them.
     */
    public function up(): void
    {
        Schema::create('product_families', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_families');
    }
};
