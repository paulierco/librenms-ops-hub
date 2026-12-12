<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\OpsHub\Console\BenchmarkScaleCommand;
use LibreNMS\Plugins\OpsHub\Console\CheckHealthCommand;
use LibreNMS\Plugins\OpsHub\Console\PruneAndRollupHistoryCommand;
use LibreNMS\Plugins\OpsHub\Console\RefreshSnapshotsCommand;
use LibreNMS\Plugins\OpsHub\Console\RunAiInvestigationCommand;
use LibreNMS\Plugins\OpsHub\Console\SyncCustomMapsCommand;
use LibreNMS\Plugins\OpsHub\Hooks\OpsHubMenu;
use LibreNMS\Plugins\OpsHub\Hooks\OpsHubSettingsHook;
use LibreNMS\Plugins\OpsHub\Services\SettingsStore;
use Throwable;

final class OpsHubServiceProvider extends ServiceProvider
{
    public const NAME = 'ops-hub';
    public const VERSION = '0.24.0';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ops-hub.php', self::NAME);
    }

    public function boot(PluginManagerInterface $plugins): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::NAME);
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, OpsHubMenu::class);
        }

        if (class_exists(\App\Plugins\Hooks\SettingsHook::class) && interface_exists(SettingsHook::class)) {
            $plugins->publishHook(self::NAME, SettingsHook::class, OpsHubSettingsHook::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                RefreshSnapshotsCommand::class,
                RunAiInvestigationCommand::class,
                CheckHealthCommand::class,
                SyncCustomMapsCommand::class,
                PruneAndRollupHistoryCommand::class,
                BenchmarkScaleCommand::class,
            ]);
        }

        $this->app->booted(function (): void {
            if (! self::isEnabled()) {
                return;
            }

            try {
                $settings = SettingsStore::all();
                if (empty($settings['schedule_enabled'])) {
                    return;
                }

                $interval = max(1, min(60, (int) ($settings['schedule_interval_minutes'] ?? 5)));
                $schedule = $this->app->make(Schedule::class);
                $event = $schedule->command('ops-hub:refresh')
                    ->withoutOverlapping(10)
                    ->runInBackground();

                if ($interval === 1) {
                    $event->everyMinute();
                } elseif ($interval <= 5) {
                    $event->everyFiveMinutes();
                } elseif ($interval <= 10) {
                    $event->everyTenMinutes();
                } elseif ($interval <= 15) {
                    $event->everyFifteenMinutes();
                } else {
                    $event->everyThirtyMinutes();
                }

                // Deterministic hourly rollup & bounded-chunk history cleanup (replaces probabilistic pruning)
                $schedule->command('ops-hub:prune-history')
                    ->hourlyAt(15)
                    ->withoutOverlapping(20)
                    ->runInBackground();

                if (! empty($settings['auto_sync_custom_maps'])) {
                    $schedule->command('ops-hub:sync-custom-maps')
                        ->dailyAt('03:15')
                        ->withoutOverlapping(30)
                        ->runInBackground();
                }
            } catch (Throwable) {
                // Non-fatal during early artisan bootstrap
            }
        });
    }

    public static function isEnabled(): bool
    {
        try {
            if (function_exists('app') && app()->bound(PluginManagerInterface::class)) {
                return app(PluginManagerInterface::class)->pluginEnabled(self::NAME);
            }
        } catch (Throwable) {
            // Fallback below
        }

        return (bool) config(self::NAME.'.enabled', true);
    }
}
