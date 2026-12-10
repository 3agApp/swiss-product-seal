<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Every organization that already exists was let in before there was
     * anything to review, so the column defaults to approved and nobody is
     * locked out the day this ships. A new distributor is written as a draft
     * by the action that creates it.
     */
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('status')->default('approved')->after('type')->index();
            $table->string('legal_name')->nullable()->after('name');
            $table->string('legal_form')->nullable()->after('legal_name');
            $table->string('registration_number', 50)->nullable()->after('legal_form');
            $table->text('business_description')->nullable()->after('vat_number');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn([
                'status', 'legal_name', 'legal_form', 'registration_number',
                'business_description', 'submitted_at', 'reviewed_at', 'rejection_reason',
            ]);
        });
    }
};
