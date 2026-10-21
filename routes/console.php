<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Agendar a verificação diária de vencimento de faturas e cotações
Schedule::command('app:check-document-status')->daily();
Schedule::command('app:check-low-stock')->daily();
Schedule::command('app:check-transfers-in-transit')->daily();
Schedule::command('subscription:check')->daily();
