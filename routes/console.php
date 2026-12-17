<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Fila do gerador (spec 8.2), rodada pelo container do scheduler com `php artisan schedule:work`
Schedule::command('gerador:despachar')->everyMinute()->withoutOverlapping();
Schedule::command('gerador:vigia')->everyFiveMinutes();
Schedule::command('gerador:limpar-cache')->dailyAt('03:00');
