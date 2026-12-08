<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Provisionamento de demonstração em produção
    |--------------------------------------------------------------------------
    |
    | Esta autorização é deliberadamente opt-in. Mesmo activa, o seeder recusa
    | bases que já contenham empresas ou utilizadores comerciais.
    |
    */
    'allow_production_seeding' => env('DEMO_DATA_PRODUCTION_ENABLED', false),
];
