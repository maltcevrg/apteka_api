<?php
namespace Solt\Bonus\Providers;

use Illuminate\Support\ServiceProvider;

class BonusServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/admin.php');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'bonus');
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');

        // Без проверки runningInConsole(): команды должны быть доступны
        // и при запуске artisan из веб-скрипта (public/obnovlenie.php).
        $this->commands([
            \Solt\Bonus\Console\LedgerCheckCommand::class,
            \Solt\Bonus\Console\LedgerRebuildCommand::class,
            \Solt\Bonus\Console\ImportCommand::class,
            \Solt\Bonus\Console\PurgeCommand::class,
            \Solt\Bonus\Console\AdminUserCommand::class,
        ]);
    }

    /**
     * Register services.
     *
     * @return void
     */
    public function register()
    {

    }
}
