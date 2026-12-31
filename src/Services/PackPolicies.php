<?php

namespace Cosmii02\ModpackManager\Services;

use App\Models\Server;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Models\PackUpdate;
use Cosmii02\ModpackManager\Models\StoredPackPolicy;
use Cosmii02\ModpackManager\Support\PackPolicy;
use Illuminate\Support\Collection;

class PackPolicies
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $declared = null;

    public function for(Server $server): ?PackPolicy
    {
        return $this->declaredFor($server) ?? $this->storedFor($server);
    }

    public function declaredFor(Server $server): ?PackPolicy
    {
        $data = $server->external_id === null ? null : ($this->declared()[$server->external_id] ?? null);

        return $data === null ? null : PackPolicy::fromArray($data);
    }

    /** Panel policies follow whichever supported pack was installed last. */
    private function storedFor(Server $server): ?PackPolicy
    {
        $settings = StoredPackPolicy::firstWhere('server_id', $server->id)?->settings;
        $install = $settings === null ? null : self::installed($server);

        return $install && in_array($install->provider, PackPolicy::PROVIDERS, true)
            ? PackPolicy::fromArray(['provider' => $install->provider, 'project' => $install->modpack_id] + $settings)
            : null;
    }

    /** @return Collection<int, Server> */
    public function servers(): Collection
    {
        return Server::query()
            ->whereIn('external_id', array_keys($this->declared()))
            ->orWhereIn('id', StoredPackPolicy::query()->select('server_id'))
            ->get();
    }

    public function installBlockedReason(Server $server): ?string
    {
        return match (true) {
            PackUpdate::where('server_id', $server->id)->active()->exists() => 'A pack update is running on this server.',
            $this->declaredFor($server) !== null => 'This server’s pack is declared in its external configuration. Change it there.',
            default => null,
        };
    }

    public static function installed(Server $server): ?ModpackInstall
    {
        return ModpackInstall::where('server_id', $server->id)->where('status', 'installed')->latest('id')->first();
    }

    /** @return array<string, array<string, mixed>> */
    private function declared(): array
    {
        $file = config('packmaster.policies_file');

        return $this->declared ??= $file
            ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)
            : [];
    }
}
