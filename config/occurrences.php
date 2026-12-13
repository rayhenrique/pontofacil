<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Central Unificada de Ocorrências
    |--------------------------------------------------------------------------
    |
    | Disponibilização operacional condicionada à homologação e à autorização na instalação.
    |
    */
    'ui_enabled' => filter_var(env('PONTOFACIL_OCCURRENCES_UI_ENABLED', false), FILTER_VALIDATE_BOOL),
];
