<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

use Illuminate\Support\Facades\Schedule;


Schedule::command('ai-chat:cleanup')->dailyAt('02:00');
// Daily WhatsApp sales report: checks every minute which stores have reached their closing time.
// Needs the server cron:  * * * * * php /path/to/artisan schedule:run
Schedule::command('reports:send-daily')->everyMinute()->withoutOverlapping(10);

Schedule::command('customer-portal:delete-expired-otps')
    ->hourly();
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');