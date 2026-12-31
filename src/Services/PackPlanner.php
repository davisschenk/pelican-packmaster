<?php

namespace Cosmii02\ModpackManager\Services;

use App\Enums\ContainerStatus;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use Cosmii02\ModpackManager\Jobs\ApplyPackUpdateJob;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Models\PackUpdate;
use Cosmii02\ModpackManager\Support\PackDecision;
use Cosmii02\ModpackManager\Support\PackPolicy;
use Cosmii02\ModpackManager\Support\PackVersion;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Decides whether a server should be updated now, and queues it. */
class PackPlanner
{
    public function __construct(
        private PackPolicies $policies,
        private PackVersions $versions,
        private MinecraftPing $ping,
        private PackNotifier $notifier,
        private DaemonServerRepository $daemon,
        private DaemonFileRepository $files,
    ) {}

    /** @return string what happened, for the page and the command output */
    public function check(Server $server): string
    {
        try {
            $result = $this->evaluate($server);
            Cache::forget("packmaster:problem:{$server->id}");
        } catch (Throwable $e) {
            $result = 'Problem: ' . $e->getMessage();
            if (Cache::get("packmaster:problem:{$server->id}") !== $result) {
                Cache::put("packmaster:problem:{$server->id}", $result, now()->addWeek());
                $this->notifier->warning($server, 'Pack updates are blocked', $e->getMessage());
            }
        }

        Cache::put(self::resultKey($server), $result, now()->addDay());

        return $result;
    }

    public static function lastResult(Server $server): ?string
    {
        return Cache::get(self::resultKey($server));
    }

    /** Start an update a person asked for, without waiting for the window or players. */
    public function startNow(PackUpdate $update): void
    {
        $this->queue($update->server, function () use ($update) {
            $update->update([
                'status' => PackUpdate::QUEUED,
                'approved' => true,
                'forced' => true,
                'error' => null,
                'rollback_attempts' => 0,
                'policy' => $this->toArray($this->policies->for($update->server) ?? $update->packPolicy()),
            ]);

            return $update;
        });
    }

    /** Let an update that needs approval run at the next opportunity. */
    public function approve(PackUpdate $update): void
    {
        $update->update(['approved' => true]);
    }

    /** Undo a finished update, including anything that happened in the world since. */
    public function undo(PackUpdate $update): void
    {
        $this->queue($update->server, function () use ($update) {
            $update->update([
                'status' => PackUpdate::ROLLING_BACK,
                'error' => 'Rolled back by a person.',
                'was_running' => !$this->isOffline($update->server),
                'rollback_attempts' => 0,
                'worker' => null,
            ]);

            return $update;
        }, ApplyPackUpdateJob::ROLL_BACK);
    }

    private function evaluate(Server $server): string
    {
        $active = PackUpdate::where('server_id', $server->id)->active()->first();
        if ($active) {
            if ($active->status !== PackUpdate::QUEUED && $active->workerIsDead()) {
                ApplyPackUpdateJob::dispatch($active->id, ApplyPackUpdateJob::RECOVER);

                return 'Recovering an interrupted update.';
            }

            return "Updating to {$active->to_label}.";
        }

        $policy = $this->policies->for($server);
        if (!$policy) {
            return 'Automatic updates are off.';
        }
        if (ModpackInstall::where('server_id', $server->id)->whereIn('status', ['pending', 'installing', 'cancelling'])->exists() || $server->status !== null) {
            return 'Waiting for the server to finish installing.';
        }

        $last = PackUpdate::where('server_id', $server->id)->where('status', '!=', PackUpdate::AWAITING_APPROVAL)->latest('id')->first();
        if ($last?->status === PackUpdate::ROLLBACK_FAILED) {
            throw new RuntimeException('The last rollback failed. Restore the backup by hand, then start an update from the Pack updates page.');
        }

        $versions = $this->versions->for($policy);
        $installed = $this->installedVersion($server, $policy, $versions);
        $decision = $installed
            ? PackDecision::make($policy, $installed, $this->withPinned($policy, $versions), $this->rejected($server), now()->toDateTimeImmutable())
            : PackDecision::update($this->firstVersion($policy, $versions));

        $pending = PackUpdate::where('server_id', $server->id)->where('status', PackUpdate::AWAITING_APPROVAL);
        (clone $pending)->when($decision->target, fn ($query) => $query->where('to_version_id', '!=', $decision->target->id))->delete();
        if (!$decision->target) {
            return 'Up to date.';
        }

        $update = $pending->first();
        if ($decision->approvalReason && !$update) {
            $update = $this->create($server, $policy, $installed, $decision, PackUpdate::AWAITING_APPROVAL);
            $this->notifier->warning($server, 'Pack update needs approval', "{$decision->target->label} is available. {$decision->approvalReason} Approve it on the Pack updates page.");
        }
        if ($decision->approvalReason && !$update->approved) {
            return "{$decision->target->label} needs approval.";
        }

        if ($last?->status === PackUpdate::FAILED && $last->to_version_id === $decision->target->id && $last->updated_at->gt(now()->subDay())) {
            return "{$decision->target->label} could not start. Trying again tomorrow.";
        }
        if (!$policy->windowIsOpen(now()->toDateTimeImmutable())) {
            return "{$decision->target->label} is waiting for the update window.";
        }
        if ($policy->onlyWhenEmpty && !$this->isOffline($server)) {
            $players = $this->ping->playersOnline($server);
            if ($players !== 0) {
                return $players === null
                    ? "{$decision->target->label} is waiting: the server did not report its player count."
                    : "{$decision->target->label} is waiting for players to leave.";
            }
        }

        $this->queue($server, function () use ($update, $server, $policy, $installed, $decision) {
            $update?->update(['status' => PackUpdate::QUEUED, 'policy' => $this->toArray($policy)]);

            return $update ?? $this->create($server, $policy, $installed, $decision, PackUpdate::QUEUED);
        });

        return "Updating to {$decision->target->label}.";
    }

    /** @param PackVersion[] $versions */
    private function installedVersion(Server $server, PackPolicy $policy, array $versions): ?PackVersion
    {
        $install = PackPolicies::installed($server) ?? $this->adoptFromEgg($server, $policy, $versions);

        if (!$install) {
            $names = array_column($this->files->setServer($server)->getDirectory('/'), 'name');
            if (in_array('mods', $names, true)) {
                throw new RuntimeException('This server already has a pack that Packmaster did not install. Link its version on the Modpacks page first.');
            }

            return null;
        }

        $project = $this->versions->project($policy);
        if ($install->provider !== $policy->provider || !in_array($install->modpack_id, [$policy->project, $project['id']], true)) {
            throw new RuntimeException("{$install->modpack_name} is installed, but the policy is for {$project['name']}.");
        }

        $version = $install->version_id
            ? $this->versions->find($policy, $install->version_id, $versions)
            : collect($versions)->first(fn (PackVersion $v) => $v->label === trim((string) $install->modpack_version));

        return $version ?? throw new RuntimeException("The installed version ({$install->modpack_version}) was not found. Link it again on the Modpacks page.");
    }

    /**
     * The CurseForge Generic egg names the pack it installed in its variables.
     *
     * @param  PackVersion[]  $versions
     */
    private function adoptFromEgg(Server $server, PackPolicy $policy, array $versions): ?ModpackInstall
    {
        $variables = $server->variables()->get()->pluck('server_value', 'env_variable');
        $id = (string) ($variables['VERSION_ID'] ?? '');
        if ($policy->provider !== 'curseforge' || (string) ($variables['PROJECT_ID'] ?? '') !== $policy->project || !ctype_digit($id)) {
            return null;
        }

        $version = $this->versions->find($policy, $id, $versions);
        $project = $this->versions->project($policy);

        return ModpackInstall::create([
            'server_id' => $server->id,
            'provider' => $policy->provider,
            'modpack_id' => $project['id'],
            'modpack_name' => $project['name'],
            'modpack_version' => $version->label,
            'version_id' => $version->id,
            'modpack_icon_url' => $project['icon'],
            'status' => 'installed',
            'steps' => array_map(fn () => ModpackInstall::STEP_DONE, (new ModpackInstall())->buildInitialSteps()),
            'progress' => 100,
            'debug_log' => ['Linked from the CurseForge egg’s variables. No files were changed.'],
        ]);
    }

    /** @param PackVersion[] $versions */
    private function firstVersion(PackPolicy $policy, array $versions): PackVersion
    {
        if ($policy->isPinned()) {
            $version = $this->versions->pinned($policy, $versions)
                ?? throw new RuntimeException("Version {$policy->version} does not exist.");
            if (!$policy->accepts($version)) {
                throw new RuntimeException("{$version->label} has no server pack. Pin another version, or allow building the server from the client pack.");
            }

            return $version;
        }

        return collect($versions)
            ->filter(fn (PackVersion $v) => $v->stability <= PackPolicy::CHANNELS[$policy->channel]
                && $policy->accepts($v)
                && $v->date <= now()->subDays($policy->minimumAgeDays))
            ->sortByDesc(fn (PackVersion $v) => $v->date)
            ->first() ?? throw new RuntimeException('No version matches the release channel, minimum age and server pack requirement.');
    }

    /**
     * @param  PackVersion[]  $versions
     * @return PackVersion[]
     */
    private function withPinned(PackPolicy $policy, array $versions): array
    {
        $pinned = $policy->isPinned() ? $this->versions->pinned($policy, $versions) : null;

        return $pinned ? [$pinned, ...$versions] : $versions;
    }

    /** @return string[] */
    private function rejected(Server $server): array
    {
        return PackUpdate::where('server_id', $server->id)->where('status', PackUpdate::ROLLED_BACK)->pluck('to_version_id')->all();
    }

    private function create(Server $server, PackPolicy $policy, ?PackVersion $installed, PackDecision $decision, string $status): PackUpdate
    {
        return PackUpdate::create([
            'server_id' => $server->id,
            'status' => $status,
            'policy' => $this->toArray($policy),
            'from_version_id' => $installed?->id,
            'from_label' => $installed?->label,
            'to_version_id' => $decision->target->id,
            'to_label' => $decision->target->label,
            'approval_reason' => $decision->approvalReason,
        ]);
    }

    /** @param \Closure(): PackUpdate $claim */
    private function queue(Server $server, \Closure $claim, string $action = ApplyPackUpdateJob::RUN): void
    {
        Cache::lock("packmaster:queue:{$server->id}", 30)->block(10, function () use ($server, $claim, $action) {
            if (PackUpdate::where('server_id', $server->id)->active()->exists()) {
                throw new RuntimeException('An update is already running on this server.');
            }
            ApplyPackUpdateJob::dispatch($claim()->id, $action);
        });
    }

    private function isOffline(Server $server): bool
    {
        return in_array($this->daemon->setServer($server)->getState(5), [ContainerStatus::Offline, ContainerStatus::Exited, ContainerStatus::Created], true);
    }

    /** @return array<string, mixed> */
    private function toArray(PackPolicy $policy): array
    {
        return [
            'provider' => $policy->provider,
            'project' => $policy->project,
            'version' => $policy->version,
            'channel' => $policy->channel,
            'minimum_age_days' => $policy->minimumAgeDays,
            'window' => $policy->window,
            'timezone' => $policy->timezone,
            'only_when_empty' => $policy->onlyWhenEmpty,
            'keep' => $policy->keep,
            'start_timeout_minutes' => $policy->startTimeoutMinutes,
            'require_server_pack' => $policy->requireServerPack,
        ];
    }

    private static function resultKey(Server $server): string
    {
        return "packmaster:result:{$server->id}";
    }
}
