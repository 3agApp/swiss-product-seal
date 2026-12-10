<?php

use App\Enums\OrganizationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The organization is what pays, so Cashier's customer columns go on it
     * rather than on a user.
     *
     * A distributor that was already working when plans arrived is given a
     * grace period to choose one rather than being cut off the day this
     * ships. The admin can move the date on each organization.
     */
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $stripeId = $table->string('stripe_id')->nullable()->index();

            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $stripeId->collation('utf8mb4_bin');
            }

            $table->string('pm_type')->nullable();
            $table->string('pm_last_four', 4)->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->boolean('billing_exempt')->default(false);
            $table->timestamp('billing_grace_ends_at')->nullable();
        });

        /**
         * Only compiling the SQL, as the identifier-length check does, there
         * are no rows to give a date to.
         */
        if (DB::pretending()) {
            return;
        }

        DB::table('organizations')
            ->where('type', OrganizationType::Distributor->value)
            ->update(['billing_grace_ends_at' => now()->addDays((int) config('billing.legacy_grace_days', 30))]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropIndex(['stripe_id']);
            $table->dropColumn(['stripe_id', 'pm_type', 'pm_last_four', 'trial_ends_at', 'billing_exempt', 'billing_grace_ends_at']);
        });
    }
};
