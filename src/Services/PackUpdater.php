<?php

namespace Cosmii02\ModpackManager\Services;

use App\Enums\ContainerStatus;
use App\Enums\ServerState;
use App\Extensions\BackupAdapter\BackupAdapterService;
use App\Extensions\BackupAdapter\Schemas\S3BackupSchema;
use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Repositories\Daemon\DaemonBackupRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Backups\DeleteBackupService;
use App\Services\Backups\InitiateBackupService;
use App\Services\Backups\ServerRestoreService;
use Closure;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Models\PackUpdate;
use Cosmii02\ModpackManager\Repositories\RetryingDaemonFileRepository;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Moves a server to another pack version, or puts it back exactly as it was.
 *
 * Until the backup is complete nothing is changed, so a failure there only
 * restarts the server. After that, any failure restores the backup.
 */
class PackUpdater
{
    public const BACKUP_PREFIX = 'Packmaster: before ';

    /** Pack-owned directories that must not mix files from two versions. The installer handles mods and libraries. */
    private const REPLACED_DIRECTORIES = ['config', 'defaultconfigs', 'kubejs', 'scripts'];

    /** Files a pack ships defaults for but the operator owns. */
    private const ALWAYS_KEPT = ['server.properties', 'user_jvm_args.txt'];

    private const POLL_SECONDS = 5;

    private const STOP_TIMEOUT = 600;

    private const BACKUP_TIMEOUT = 3600;

    private const RESTORE_TIMEOUT = 3600;

    /** A crashed server is restarted by Wings, so only a lasting stop counts as a failed start. */
    private const STOPPED_GRACE = 90;

    /** How long the server must keep answering before the update counts. */
    private const HEALTHY_SECONDS = 30;

    private const MAX_ROLLBACK_ATTEMPTS = 3;

    public function __construct(
        private ModpackInstallService $installer,
        private PackVersions $versions,
        private MinecraftPing $ping,
        private PackNotifier $notifier,
        private RetryingDaemonFileRepository $files,
        private DaemonServerRepository $daemon,
        private DaemonBackupRepository $daemonBackups,
        private InitiateBackupService $initiateBackup,
        private DeleteBackupService $deleteBackup,
        private ServerRestoreService $restores,
    ) {}

    public function run(PackUpdate $update): void
    {
        // Another worker, or an earlier delivery of this job, already has it.
        if (!PackUpdate::whereKey($update->id)->where('status', PackUpdate::QUEUED)->update(['status' => PackUpdate::PREPARING])) {
            return;
        }
        $update->refresh();
        $update->claimForThisProcess();
        $server = $this->bind($update);

        try {
            if (!$this->prepare($update, $server)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);
            $this->restartIfNeeded($update, $server);
            $this->finish($update, PackUpdate::FAILED, $e->getMessage());
            $this->notifier->failure($server, 'Pack update did not start', "{$update->to_label} was not installed and nothing was changed: {$e->getMessage()}");

            return;
        }

        try {
            $update->update(['status' => PackUpdate::INSTALLING]);
            $this->install($update, $server);

            if (!$update->isFirstInstall()) {
                $this->startAndCheck($update, $server);
            }
        } catch (Throwable $e) {
            report($e);
            $update->update(['error' => $e->getMessage()]);
            $update->appendLog('Update failed: ' . $e->getMessage());
            $this->rollBack($update);

            return;
        }

        if (!$update->isFirstInstall() && !$update->was_running) {
            try {
                $this->stop($update, $server);
            } catch (Throwable $e) {
                // The update itself worked, so this must not roll it back.
                report($e);
                $update->appendLog($e->getMessage());
            }
        }

        $this->finish($update, PackUpdate::SUCCEEDED);
        $this->notifier->success(
            $server,
            $update->isFirstInstall() ? 'Pack installed' : 'Pack updated',
            $update->isFirstInstall()
                ? "{$update->to_label} is installed. Start the server and accept the EULA to play."
                : "Updated from {$update->from_label} to {$update->to_label}.",
        );
    }

    /** Put the files and egg settings from before the update back. Safe to repeat. */
    public function rollBack(PackUpdate $update): void
    {
        $server = $this->bind($update);
        $update->claimForThisProcess();
        $update->update(['status' => PackUpdate::ROLLING_BACK, 'rollback_attempts' => $update->rollback_attempts + 1]);
        $update->appendLog('Restoring ' . ($update->from_label ?? 'the previous files') . ' from the backup…');

        try {
            $backup = $update->backup;
            if (!$backup?->is_successful) {
                throw new RuntimeException('The backup from before the update no longer exists.');
            }

            // These files are about to be replaced, so there is nothing to save.
            $this->daemon->power('kill');
            $this->waitUntil(fn () => $this->isStopped(), self::STOP_TIMEOUT, 'The server did not stop for the rollback.');

            $this->restoreServerConfig($update, $server);
            $this->restoreBackup($backup, $server);

            if ($update->install_id) {
                ModpackInstall::whereKey($update->install_id)->update([
                    'status' => 'failed',
                    'error_message' => 'Rolled back: ' . mb_substr((string) $update->error, 0, 500),
                ]);
            }

            if ($update->was_running) {
                $this->startAndCheck($update, $server);
            }
        } catch (Throwable $e) {
            report($e);
            $update->appendLog('Rollback failed: ' . $e->getMessage());
            $this->finish($update, PackUpdate::ROLLBACK_FAILED, trim($update->error . ' Rollback failed: ' . $e->getMessage()));
            $this->notifier->failure($server, 'Rollback failed, needs attention', "{$update->to_label} failed and the backup could not be restored: {$e->getMessage()} The backup is still in the Backups tab.");

            return;
        }

        $this->finish($update, PackUpdate::ROLLED_BACK, $update->error);
        $this->notifier->failure($server, 'Pack update rolled back', "{$update->to_label} was undone and " . ($update->from_label ?? 'the previous files') . " restored. It will not be tried again automatically. {$update->error}");
    }

    /** Take over an update whose worker died. */
    public function recover(PackUpdate $update): void
    {
        $server = $this->bind($update);
        $update->appendLog('The worker running this update stopped.');

        if ($update->status === PackUpdate::PREPARING) {
            $this->restartIfNeeded($update, $server);
            $this->finish($update, PackUpdate::FAILED, 'The worker stopped before anything was changed.');

            return;
        }

        if ($update->rollback_attempts >= self::MAX_ROLLBACK_ATTEMPTS) {
            $this->finish($update, PackUpdate::ROLLBACK_FAILED, 'The rollback was interrupted too many times.');
            $this->notifier->failure($server, 'Rollback failed, needs attention', 'The rollback was interrupted too many times. The backup is still in the Backups tab.');

            return;
        }

        $update->update(['error' => $update->error ?: 'The worker stopped during the update.']);
        $this->rollBack($update);
    }

    private function bind(PackUpdate $update): Server
    {
        $server = $update->server()->firstOrFail();
        $this->files->setServer($server);
        $this->daemon->setServer($server);
        $this->daemonBackups->setServer($server);

        return $server;
    }

    /** @return bool false when players joined while the update was queued, so it was dropped */
    private function prepare(PackUpdate $update, Server $server): bool
    {
        if ($server->status !== null) {
            throw new RuntimeException('The server is installing, suspended or restoring a backup.');
        }

        $state = $this->daemon->getState(10);
        if ($state === null) {
            throw new RuntimeException('Wings did not answer.');
        }
        $running = !$this->isStopped($state);
        $update->update(['was_running' => $running]);

        if ($running) {
            $players = $this->ping->playersOnline($server);
            if (!$update->forced && $update->packPolicy()->onlyWhenEmpty && $players !== 0) {
                $update->delete();

                return false;
            }
            if ($players !== 0) {
                $server->send('say Restarting in 60 seconds to update the modpack.');
                Sleep::for(60)->seconds();
            }
            $this->stop($update, $server);
        }

        $this->backUp($update, $server);

        return true;
    }

    private function stop(PackUpdate $update, Server $server): void
    {
        $update->appendLog('Stopping the server…');
        $this->daemon->power('stop');
        // Never killed here: that could lose the world save the backup needs.
        $this->waitUntil(fn () => $this->isStopped(), self::STOP_TIMEOUT, 'The server did not stop within 10 minutes. Check that it is still running.');
    }

    private function backUp(PackUpdate $update, Server $server): void
    {
        $own = $server->backups()->where('name', 'like', self::BACKUP_PREFIX . '%')->where('is_locked', false)->orderBy('created_at');
        if ($server->backup_limit && $server->backups()->nonFailed()->count() >= $server->backup_limit) {
            // Only ever make room by removing our own older backups.
            $oldest = $own->first()
                ?? throw new RuntimeException('All backup slots are in use. Delete a backup or raise the limit.');
            $this->deleteBackup->handle($oldest);
        }

        $update->appendLog('Creating a backup…');
        $backup = $this->initiateBackup
            // Matches nothing, but stops Wings from applying .pelicanignore: a partial backup cannot be rolled back to.
            ->setIgnoredFiles(['/.packmaster-no-exclusions'])
            ->handle($server, self::BACKUP_PREFIX . $update->to_label);
        $this->waitUntil(fn () => $backup->refresh()->completed_at !== null, self::BACKUP_TIMEOUT, 'The backup did not finish within an hour.');
        if (!$backup->is_successful) {
            throw new RuntimeException('The backup failed.');
        }

        $update->update([
            'backup_id' => $backup->id,
            'server_config' => [
                'egg_id' => $server->egg_id,
                'image' => $server->image,
                'startup' => $server->startup,
                'skip_scripts' => $server->skip_scripts,
                'variables' => ServerVariable::where('server_id', $server->id)->pluck('variable_value', 'variable_id')->all(),
            ],
        ]);
        $update->appendLog('Backup complete.');
    }

    private function install(PackUpdate $update, Server $server): void
    {
        $policy = $update->packPolicy();
        $version = $this->versions->find($policy, $update->to_version_id, $this->versions->for($policy))
            ?? throw new RuntimeException("Version {$update->to_version_id} is no longer available.");
        $project = $this->versions->project($policy);

        $record = ModpackInstall::create([
            'server_id' => $server->id,
            'provider' => $policy->provider,
            'modpack_id' => $project['id'],
            'modpack_name' => $project['name'],
            'modpack_version' => $version->label,
            'version_id' => $version->id,
            'modpack_icon_url' => $project['icon'],
            'status' => 'installing',
            'steps' => (new ModpackInstall())->buildInitialSteps(),
            'progress' => 0,
            'debug_log' => [],
        ]);
        $update->update(['install_id' => $record->id]);

        $stash = ".packmaster-keep-{$update->id}";
        $kept = $update->isFirstInstall() ? [] : $this->existing([...self::ALWAYS_KEPT, ...$policy->keep]);
        if ($kept) {
            $this->files->renameFiles('/', array_map(fn (string $path) => ['from' => $path, 'to' => "{$stash}/{$path}"], $kept));
        }
        if (!$update->isFirstInstall()) {
            $this->delete($this->existing(self::REPLACED_DIRECTORIES));
        }

        $update->appendLog("Installing {$version->label}…");
        $this->installer->install($record, ['create_backup' => false, 'delete_existing' => false], $this->versions->installSpec($policy, $version));

        // A cancelled install returns normally.
        if ($record->refresh()->status !== 'installed') {
            throw new RuntimeException($record->error_message ?: 'The install was cancelled.');
        }

        if ($kept) {
            $this->delete($this->existing($kept));
            $this->files->renameFiles('/', array_map(fn (string $path) => ['from' => "{$stash}/{$path}", 'to' => $path], $kept));
            // Wings ignores renames of missing files, so check the result.
            $missing = array_diff($kept, $this->existing($kept));
            if ($missing) {
                throw new RuntimeException('Could not put back kept files: ' . implode(', ', $missing));
            }
            $this->delete([$stash]);
            $update->appendLog('Kept ' . implode(', ', $kept) . '.');
        }
    }

    private function startAndCheck(PackUpdate $update, Server $server): void
    {
        $minutes = $update->packPolicy()->startTimeoutMinutes;
        $update->appendLog('Starting the server…');
        $this->daemon->sync();
        $this->daemon->power('start');

        $deadline = now()->addMinutes($minutes);
        $stoppedSince = null;
        $healthySince = null;
        while (now() < $deadline) {
            Sleep::for(self::POLL_SECONDS)->seconds();

            if ($this->isStopped()) {
                $healthySince = null;
                $stoppedSince ??= now();
                if ($stoppedSince->diffInSeconds(now()) >= self::STOPPED_GRACE) {
                    $this->logConsole($update);
                    throw new RuntimeException('The server stopped while starting.');
                }

                continue;
            }
            $stoppedSince = null;

            if ($this->ping->playersOnline($server) === null) {
                $healthySince = null;

                continue;
            }
            $healthySince ??= now();
            if ($healthySince->diffInSeconds(now()) >= self::HEALTHY_SECONDS) {
                $update->appendLog('The server is up.');

                return;
            }
        }

        $this->logConsole($update);
        throw new RuntimeException("The server was not ready within {$minutes} minutes.");
    }

    private function restoreServerConfig(PackUpdate $update, Server $server): void
    {
        $config = $update->server_config;
        DB::transaction(function () use ($config, $server) {
            $server->forceFill([
                'egg_id' => $config['egg_id'],
                'image' => $config['image'],
                'startup' => $config['startup'],
                'skip_scripts' => $config['skip_scripts'],
                // A failed loader install leaves a status that blocks the restore.
                'status' => null,
            ])->saveOrFail();
            ServerVariable::where('server_id', $server->id)->delete();
            foreach ($config['variables'] as $id => $value) {
                ServerVariable::create(['server_id' => $server->id, 'variable_id' => $id, 'variable_value' => $value]);
            }
        });
        $server->refresh();
        $this->daemon->sync();
    }

    private function restoreBackup(Backup $backup, Server $server): void
    {
        $startedAt = now()->subSecond();
        $this->restores->whileRestoring($backup, function () use ($backup, $server) {
            if ($this->restores->isRestoringIntoNewServer($backup, $server->node_id)) {
                throw new RuntimeException('The backup is being restored into another server.');
            }
            $server->update(['status' => ServerState::RestoringBackup]);
            try {
                $this->daemonBackups->restore($backup, $this->downloadUrl($backup), truncate: true);
            } catch (Throwable $e) {
                $server->update(['status' => null]);
                throw $e;
            }
        });

        $this->waitUntil(fn () => $server->refresh()->status !== ServerState::RestoringBackup, self::RESTORE_TIMEOUT, 'The restore did not finish within an hour.');

        // Wings reports success and failure the same way, except in the activity log.
        $failed = ActivityLog::where('event', 'server:backup.restore-failed')
            ->where('timestamp', '>=', $startedAt)
            ->whereHas('subjects', fn ($query) => $query->where('subject_type', $backup->getMorphClass())->where('subject_id', $backup->id))
            ->exists();
        if ($failed) {
            throw new RuntimeException('Wings could not restore the backup.');
        }
    }

    private function downloadUrl(Backup $backup): ?string
    {
        $schema = app(BackupAdapterService::class)->get($backup->backupHost->schema);

        return $schema instanceof S3BackupSchema
            ? $schema->getObjectLink($backup->backupHost, $schema->objectKey($backup), 60)
            : null;
    }

    private function restartIfNeeded(PackUpdate $update, Server $server): void
    {
        try {
            if ($update->was_running && $this->isStopped()) {
                $this->daemon->power('start');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function finish(PackUpdate $update, string $status, ?string $error = null): void
    {
        $update->update(['status' => $status, 'error' => $error, 'worker' => null]);
        $update->appendLog(match ($status) {
            PackUpdate::SUCCEEDED => 'Update complete.',
            PackUpdate::ROLLED_BACK => 'Rollback complete.',
            default => 'Stopped: ' . $error,
        });
    }

    /** Wings not answering is not the same as the server being stopped. */
    private function isStopped(?ContainerStatus $state = null): bool
    {
        return in_array($state ?? $this->daemon->getState(10), [
            ContainerStatus::Offline,
            ContainerStatus::Exited,
            ContainerStatus::Created,
            ContainerStatus::Dead,
        ], true);
    }

    /**
     * @param  string[]  $paths
     * @return string[] the paths that exist
     */
    private function existing(array $paths): array
    {
        $listings = [];

        return array_values(array_filter(array_unique($paths), function (string $path) use (&$listings) {
            $directory = dirname("/{$path}");
            try {
                $listings[$directory] ??= array_column($this->files->getDirectory($directory), 'name');
            } catch (RequestException $e) {
                // Wings answers 404 for a missing directory; anything else must not look like "no file".
                if (!$e->response->notFound()) {
                    throw $e;
                }
                $listings[$directory] = [];
            }

            return in_array(basename($path), $listings[$directory], true);
        }));
    }

    /** @param string[] $paths */
    private function delete(array $paths): void
    {
        // Wings rejects an empty list.
        if ($paths) {
            $this->files->deleteFiles('/', $paths);
        }
    }

    private function logConsole(PackUpdate $update): void
    {
        try {
            $lines = explode("\n", trim($this->files->getContent('/logs/latest.log', 20 * 1024 * 1024)));
            $update->appendLog("Last console lines:\n" . mb_strcut(implode("\n", array_slice($lines, -30)), 0, 8000));
        } catch (Throwable) {
            $update->appendLog('The console log could not be read.');
        }
    }

    private function waitUntil(Closure $done, int $seconds, string $message): void
    {
        $deadline = now()->addSeconds($seconds);
        while (!$done()) {
            if (now() >= $deadline) {
                throw new RuntimeException($message);
            }
            Sleep::for(self::POLL_SECONDS)->seconds();
        }
    }
}
