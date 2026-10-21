<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Transferências em trânsito: dias até serem consideradas atrasadas
    |--------------------------------------------------------------------------
    |
    | Uma transferência enviada que continua em trânsito passado este número de dias
    | é assinalada como atrasada (no dashboard e na lista) e gera um aviso, para
    | mercadoria a caminho não ficar esquecida. O aviso repete-se a cada tantos dias
    | enquanto a transferência continuar em trânsito.
    |
    */

    'transit_alert_days' => (int) env('INVENTORY_TRANSIT_ALERT_DAYS', 3),

];
