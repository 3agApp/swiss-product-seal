<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Distributor declaration
    |--------------------------------------------------------------------------
    |
    | The declaration a distributor signs when it applies. The wording lives
    | in resources/contracts/distributor-declaration/{version}/{locale}.md,
    | and every signature records the version it was given, so publishing a
    | new wording means adding a folder and changing this value -- never
    | editing a folder somebody has already signed.
    |
    */

    'distributor_declaration' => [
        'version' => env('DISTRIBUTOR_DECLARATION_VERSION', '2026-12'),
    ],

];
