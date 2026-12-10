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

    /*
    |--------------------------------------------------------------------------
    | Stripe billing portal configuration
    |--------------------------------------------------------------------------
    |
    | The Stripe account also sells other 3ag products, so the billing portal
    | uses a configuration of its own rather than the account default. Create
    | it with `php artisan billing:sync-portal` and put the ID it prints here.
    |
    */

    'portal_configuration' => env('STRIPE_PORTAL_CONFIGURATION'),

];
