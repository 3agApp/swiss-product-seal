<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What a distributor can buy and what it allows. The prices themselves
     * live in Stripe; the amounts here are only what the plan page shows, so
     * they are kept beside the Stripe price they describe. A limit left
     * empty is no limit.
     */
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('stripe_monthly_price_id')->nullable()->unique();
            $table->string('stripe_yearly_price_id')->nullable()->unique();
            $table->unsignedInteger('monthly_price')->nullable();
            $table->unsignedInteger('yearly_price')->nullable();
            $table->unsignedInteger('max_products')->nullable();
            $table->unsignedInteger('max_members')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
