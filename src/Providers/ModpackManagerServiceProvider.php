<?php

namespace Cosmii02\ModpackManager\Providers;

use Cosmii02\ModpackManager\Jobs\ApplyPackUpdateJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class ModpackManagerServiceProvider extends ServiceProvider
{
    /** Longer than any job's timeout, so a running one is never handed out twice. */
    private const QUEUE_RETRY_AFTER = ApplyPackUpdateJob::TIMEOUT + 600;

    public function register(): void
    {
        config()->set('queue.connections.packmaster', [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'packmaster',
            'retry_after' => self::QUEUE_RETRY_AFTER,
            'after_commit' => false,
        ]);
    }

    public function boot(): void
    {
        // Pelican auto-discovers plugin config (`config/packmaster.php` is
        // loaded into the `packmaster` config key before providers are
        // registered), views (under the `packmaster::` namespace),
        // migrations and artisan commands, so none of that is registered here.
        // We only need to wire up our scheduled task.
        $this->scheduleUpdateChecks();

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule
            ->command('packmaster:run-updates')
            ->everyFiveMinutes()
            ->withoutOverlapping(30)
            ->runInBackground());
    }

    /**
     * Register the recurring update check with Pelican's scheduler
     * (driven by the panel's `php artisan schedule:run` cron entry).
     */
    private function scheduleUpdateChecks(): void
    {
        if (!config('packmaster.update_checks_enabled', true)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $event = $schedule->command('packmaster:check-updates')
                ->withoutOverlapping()
                ->runInBackground();

            match (config('packmaster.update_check_frequency', 'daily')) {
                'hourly'          => $event->hourly(),
                'every_six_hours' => $event->everySixHours(),
                'twice_daily'     => $event->twiceDaily(),
                'weekly'          => $event->weekly(),
                default           => $event->daily(),
            };
        });
    }
}
