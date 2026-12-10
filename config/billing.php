<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Grace period for distributors already working
    |--------------------------------------------------------------------------
    |
    | Distributors that existed before plans arrived keep working without one
    | for this many days. Set once, when the migration runs; the admin can
    | move the date on each organization afterwards.
    |
    */

    'legacy_grace_days' => (int) env('BILLING_LEGACY_GRACE_DAYS', 30),

];
