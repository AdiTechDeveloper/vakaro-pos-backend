<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // $middleware->statefulApi();
        $middleware->alias([
            'token.expiry' => \App\Http\Middleware\CheckTokenExpiry::class,
            'extend.token' => \App\Http\Middleware\ExtendTokenExpiry::class,
            'check.superadmin' => \App\Http\Middleware\CheckSuperAdmin::class,
            'check.admin' => \App\Http\Middleware\IsAdmin::class,
            'api.auth.response' => \App\Http\Middleware\ApiAuthResponse::class,
            'feature' => \App\Http\Middleware\CheckFeature::class,
        ]);

        $middleware->api(append: [\App\Http\Middleware\EnsureStoreActive::class]);

        // Delivery role wale token ko sirf /api/delivery/* tak rakhta hai (POS ke baaki APIs band)
        $middleware->appendToGroup('api', \App\Http\Middleware\BlockDeliveryRole::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->withCommands([
        App\Console\Commands\DeleteExpiredTokens::class,
        App\Console\Commands\GenerateStockExpiryAlerts::class,
        App\Console\Commands\GenerateAiInsights::class,
        App\Console\Commands\SendDailySalesReports::class,
        App\Console\Commands\WhatsAppTest::class,
    ])
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule) {
        $schedule->command('tokens:cleanup')->daily();
        $schedule->command('app:generate-stock-expiry-alerts')->daily();
        $schedule->command('app:generate-ai-insights')->dailyAt('23:55');
    })
    ->create();