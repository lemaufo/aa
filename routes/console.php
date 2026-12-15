<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('aa:sincronizar-cancelaciones')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('aa:importar-traspasos')->everyMinute()->withoutOverlapping()
    ->when(fn () => config('aa.origen') === 'firebird');
Schedule::command('aa:purgar-evidencias')->dailyAt('03:00');
// Respaldos (config/backup.php): limpia los viejos, respalda y revisa que el último sea de hoy. Solo con AA_RESPALDOS=true.
Schedule::command('backup:clean')->dailyAt('01:30')->withoutOverlapping()->when(fn () => config('aa.respaldos.activos'));
Schedule::command('backup:run')->dailyAt('02:00')->withoutOverlapping()->when(fn () => config('aa.respaldos.activos'));
Schedule::command('backup:monitor')->dailyAt('08:00')->when(fn () => config('aa.respaldos.activos'));
