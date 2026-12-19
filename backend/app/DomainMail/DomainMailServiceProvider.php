<?php

declare(strict_types=1);

namespace App\DomainMail;

use App\DomainMail\Commands\SyncDomainMailCommand;
use App\DomainMail\Contracts\MailboxProviderInterface;
use App\DomainMail\Services\CpanelUapiMailboxDriver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class DomainMailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'services.mail_ops');
        $this->app->singleton(MailboxProviderInterface::class, CpanelUapiMailboxDriver::class);
        $this->commands([SyncDomainMailCommand::class]);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('mail:sync --mode=shared')
                ->everyFiveMinutes()
                ->withoutOverlapping();

            $schedule->command('mail:sync --mode=quotas')
                ->hourly()
                ->withoutOverlapping();
        });
    }
}
