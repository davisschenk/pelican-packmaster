<?php

namespace Cosmii02\ModpackManager\Models;

use App\Models\Backup;
use App\Models\Server;
use Cosmii02\ModpackManager\Support\PackPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to move a server to another pack version.
 *
 * @property int $id
 * @property int $server_id
 * @property string $status
 * @property array $policy
 * @property string|null $from_version_id null for a first install
 * @property string $to_version_id
 * @property string $to_label
 * @property bool $approved
 * @property bool $forced started by a person, so it skips the window and player checks
 * @property bool $was_running
 * @property array|null $server_config egg settings to put back on rollback
 * @property array|null $worker the process running this update
 * @property array|null $log
 * @property Server|null $server
 * @property Backup|null $backup
 */
class PackUpdate extends Model
{
    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const QUEUED = 'queued';

    /** Nothing in the server's files has changed yet. */
    public const PREPARING = 'preparing';

    public const INSTALLING = 'installing';

    public const ROLLING_BACK = 'rolling_back';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const ROLLED_BACK = 'rolled_back';

    public const ROLLBACK_FAILED = 'rollback_failed';

    public const ACTIVE = [self::QUEUED, self::PREPARING, self::INSTALLING, self::ROLLING_BACK];

    protected $table = 'packmaster_updates';

    protected $guarded = ['id'];

    protected $casts = [
        'policy' => 'array',
        'approved' => 'boolean',
        'forced' => 'boolean',
        'was_running' => 'boolean',
        // Egg variables can hold credentials.
        'server_config' => 'encrypted:array',
        'worker' => 'array',
        'log' => 'array',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function isFirstInstall(): bool
    {
        return $this->from_version_id === null;
    }

    public function packPolicy(): PackPolicy
    {
        return PackPolicy::fromArray($this->policy);
    }

    public function appendLog(string $message): void
    {
        $this->update(['log' => [...($this->log ?? []), '[' . now()->format('Y-m-d H:i:s') . '] ' . $message]]);
    }

    public function claimForThisProcess(): void
    {
        $this->update(['worker' => self::currentProcess()]);
    }

    /** True when the process that ran this update is known to be gone, e.g. after a reboot. */
    public function workerIsDead(): bool
    {
        $worker = $this->worker;
        $current = self::currentProcess();

        if (!$worker || $worker['host'] !== $current['host'] || !is_dir('/proc/self')) {
            return false;
        }

        return $worker['boot'] !== $current['boot'] || !is_dir("/proc/{$worker['pid']}");
    }

    /** @return array{host: string, boot: string, pid: int} */
    private static function currentProcess(): array
    {
        return [
            'host' => (string) gethostname(),
            'boot' => trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id')),
            'pid' => (int) getmypid(),
        ];
    }
}
