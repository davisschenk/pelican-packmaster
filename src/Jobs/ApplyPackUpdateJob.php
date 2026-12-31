<?php

namespace Cosmii02\ModpackManager\Jobs;

use Cosmii02\ModpackManager\Models\PackUpdate;
use Cosmii02\ModpackManager\Services\CurseForgeService;
use Cosmii02\ModpackManager\Services\ModrinthService;
use Cosmii02\ModpackManager\Services\PackUpdater;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Runs a queued update, or finishes one that was interrupted or must be undone. */
class ApplyPackUpdateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, UsesInstallQueue;

    /** Backup, install, first start and rollback can each take an hour. */
    public const TIMEOUT = 4 * 3600;

    public const RUN = 'run';

    public const RECOVER = 'recover';

    public const ROLL_BACK = 'roll_back';

    public int $timeout = self::TIMEOUT;

    public bool $failOnTimeout = true;

    public int $tries = 1;

    public function __construct(public readonly int $updateId, public readonly string $action = self::RUN)
    {
        $this->useInstallQueue();
    }

    public function handle(PackUpdater $updater): void
    {
        // A deploy can replace the plugin's files during the update; load these first.
        class_exists(CurseForgeService::class);
        class_exists(ModrinthService::class);

        $update = PackUpdate::find($this->updateId);
        match (true) {
            !$update => null,
            $this->action === self::RUN => $updater->run($update),
            $this->action === self::RECOVER && $update->isActive() && $update->workerIsDead() => $updater->recover($update),
            $this->action === self::ROLL_BACK && $update->status === PackUpdate::ROLLING_BACK => $updater->rollBack($update),
            default => null,
        };
    }

    public function failed(?Throwable $e): void
    {
        // Marks the worker as gone so the scheduler recovers the update.
        PackUpdate::whereKey($this->updateId)->active()->get()
            ->each(fn (PackUpdate $update) => $update->update([
                'worker' => ['host' => (string) gethostname(), 'boot' => 'failed', 'pid' => 0],
                'error' => $update->error ?: $e?->getMessage(),
            ]));
    }
}
