<?php

namespace Cosmii02\ModpackManager\Services;

use Cosmii02\ModpackManager\Support\PackPolicy;
use Cosmii02\ModpackManager\Support\PackVersion;
use Illuminate\Support\Facades\Cache;

class PackVersions
{
    /** @return PackVersion[] */
    public function for(PackPolicy $policy): array
    {
        $versions = Cache::remember(
            "packmaster:versions:{$policy->provider}:{$policy->project}",
            now()->addMinutes(30),
            fn () => $policy->provider === 'curseforge'
                ? app(CurseForgeService::class)->getFiles((int) $policy->project)
                : app(ModrinthService::class)->getVersions($policy->project),
        );

        if ($policy->provider === 'modrinth') {
            $modrinth = app(ModrinthService::class);

            return array_map(fn (array $v) => PackVersion::fromModrinth($v, $modrinth->getPrimaryFileUrl($v['files'])), $versions);
        }

        $clientFiles = array_filter($versions, fn (array $f) => !$f['isServerPack'] && empty($f['parentProjectFileId']));

        return array_values(array_map(PackVersion::fromCurseForge(...), $clientFiles));
    }

    /**
     * Find a version by ID, including ones too old for the list. A CurseForge
     * server pack resolves to the client file it belongs to.
     *
     * @param  PackVersion[]  $versions
     */
    public function find(PackPolicy $policy, string $id, array $versions): ?PackVersion
    {
        foreach ($versions as $version) {
            if ($version->is($id)) {
                return $version;
            }
        }

        if ($policy->provider !== 'curseforge') {
            return null;
        }

        $curseforge = app(CurseForgeService::class);
        $file = $curseforge->getFile((int) $policy->project, (int) $id);
        if (!empty($file['parentProjectFileId'])) {
            $file = ['serverPackFileId' => $id] + $curseforge->getFile((int) $policy->project, (int) $file['parentProjectFileId']);
        }

        return PackVersion::fromCurseForge($file);
    }

    /** @return array{id: string, name: string, icon: ?string} */
    public function project(PackPolicy $policy): array
    {
        $project = $policy->provider === 'curseforge'
            ? app(CurseForgeService::class)->getMod((int) $policy->project)
            : app(ModrinthService::class)->getProject($policy->project);

        return [
            'id' => (string) ($project['id'] ?? $policy->project),
            'name' => (string) ($project['name'] ?? $policy->project),
            'icon' => $project['iconUrl'] ?? null,
        ];
    }

    /** @return array<string, mixed> the spec ModpackInstallService installs from */
    public function installSpec(PackPolicy $policy, PackVersion $version): array
    {
        return $policy->provider === 'curseforge'
            ? [
                'provider' => 'curseforge',
                'mod_id' => (int) $policy->project,
                'file_id' => (int) $version->id,
                'preferred_loader' => $version->loaders[0] ?? null,
            ]
            : [
                'provider' => 'modrinth',
                'project_id' => $policy->project,
                'version_id' => $version->id,
                'mrpack_url' => $version->url,
            ];
    }
}
