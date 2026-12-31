<?php

namespace Cosmii02\ModpackManager\Support;

use DateTimeImmutable;

/** One published version of a pack, in the same shape for every provider. */
final class PackVersion
{
    private const LOADERS = ['forge', 'neoforge', 'fabric', 'quilt'];

    /**
     * @param  string[]  $minecraft
     * @param  string[]  $loaders
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly DateTimeImmutable $date,
        public readonly int $stability = 1,
        public readonly array $minecraft = [],
        public readonly array $loaders = [],
        public readonly ?string $serverPackId = null,
        public readonly ?string $url = null,
    ) {}

    /** @param array<string, mixed> $file a file from CurseForgeService */
    public static function fromCurseForge(array $file): self
    {
        return new self(
            id: (string) $file['id'],
            label: trim((string) $file['displayName']),
            date: new DateTimeImmutable((string) ($file['fileDate'] ?: '1970-01-01')),
            stability: (int) ($file['releaseType'] ?? 1),
            minecraft: self::minecraftIn($file['gameVersions'] ?? []),
            loaders: self::loadersIn($file['gameVersions'] ?? []),
            serverPackId: empty($file['serverPackFileId']) ? null : (string) $file['serverPackFileId'],
        );
    }

    /**
     * The client files in a CurseForge listing. Some projects only link a server
     * pack to its client file from the server pack's side.
     *
     * @param  array<int, array<string, mixed>>  $files
     * @return self[]
     */
    public static function listFromCurseForge(array $files): array
    {
        $isServerPack = fn (array $file) => $file['isServerPack'] || !empty($file['parentProjectFileId']);
        $serverPacks = [];
        foreach (array_filter($files, $isServerPack) as $file) {
            foreach (['parentProjectFileId', 'alternateFileId'] as $link) {
                if (!empty($file[$link])) {
                    $serverPacks[(string) $file[$link]] = $file['id'];
                }
            }
        }

        return array_values(array_map(
            fn (array $file) => self::fromCurseForge(['serverPackFileId' => $file['serverPackFileId'] ?: ($serverPacks[(string) $file['id']] ?? null)] + $file),
            array_filter($files, fn (array $file) => !$isServerPack($file))
        ));
    }

    /** @param array<string, mixed> $version a version from ModrinthService */
    public static function fromModrinth(array $version, ?string $url): self
    {
        return new self(
            id: (string) $version['id'],
            label: trim((string) ($version['versionNumber'] ?: $version['name'])),
            date: new DateTimeImmutable((string) $version['datePublished']),
            stability: ['release' => 1, 'beta' => 2, 'alpha' => 3][$version['versionType'] ?? 'release'] ?? 3,
            minecraft: self::minecraftIn($version['gameVersions'] ?? []),
            loaders: self::loadersIn($version['loaders'] ?? []),
            url: $url,
        );
    }

    public function is(string $id): bool
    {
        return $this->id === $id || $this->serverPackId === $id;
    }

    /**
     * Whether a world can move between the two without a Minecraft or loader change.
     * An unknown Minecraft version counts as a change; packs often leave out the loader.
     */
    public function isCompatibleWith(self $other): bool
    {
        if (!array_intersect($this->minecraft, $other->minecraft)) {
            return false;
        }

        return !$this->loaders || !$other->loaders || array_intersect($this->loaders, $other->loaders);
    }

    /** @return string[] */
    private static function minecraftIn(array $tags): array
    {
        return array_values(array_filter(
            array_map(fn ($tag) => trim((string) $tag), $tags),
            fn (string $tag) => preg_match('/^\d+\.\d+(\.\d+)?$/', $tag) === 1
        ));
    }

    /** @return string[] */
    private static function loadersIn(array $tags): array
    {
        return array_values(array_intersect(
            array_map(fn ($tag) => strtolower(trim((string) $tag)), $tags),
            self::LOADERS
        ));
    }
}
