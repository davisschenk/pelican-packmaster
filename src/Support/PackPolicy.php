<?php

namespace Cosmii02\ModpackManager\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** What a server's modpack should be, and when it may be changed. */
final class PackPolicy
{
    public const PROVIDERS = ['curseforge', 'modrinth'];

    /** Channel => the least stable releases it accepts. */
    public const CHANNELS = ['release' => 1, 'beta' => 2, 'alpha' => 3];

    public const LATEST = 'latest';

    /**
     * @param  string[]  $keep  paths relative to the server root
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $project,
        public readonly string $version = self::LATEST,
        public readonly string $channel = 'release',
        public readonly int $minimumAgeDays = 3,
        public readonly ?string $window = null,
        public readonly string $timezone = 'UTC',
        public readonly bool $onlyWhenEmpty = true,
        public readonly array $keep = [],
        public readonly int $startTimeoutMinutes = 20,
        public readonly bool $requireServerPack = true,
    ) {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException("Unsupported pack provider '{$provider}'.");
        }
        if ($project === '' || $version === '') {
            throw new InvalidArgumentException('A pack needs a project and a version.');
        }
        if ($provider === 'curseforge' && (!ctype_digit($project) || ($version !== self::LATEST && !ctype_digit($version)))) {
            throw new InvalidArgumentException('CurseForge projects and versions are numeric IDs.');
        }
        if (!isset(self::CHANNELS[$channel])) {
            throw new InvalidArgumentException("Unknown release channel '{$channel}'.");
        }
        if ($minimumAgeDays < 0 || $startTimeoutMinutes < 1) {
            throw new InvalidArgumentException('Pack ages and timeouts must be positive.');
        }
        if ($window !== null) {
            self::parseWindow($window);
        }
        new DateTimeZone($timezone);
        foreach ($keep as $path) {
            if (!self::isSafePath($path)) {
                throw new InvalidArgumentException("Unsafe keep path '{$path}'.");
            }
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            provider: (string) ($data['provider'] ?? ''),
            project: trim((string) ($data['project'] ?? '')),
            version: trim((string) ($data['version'] ?? self::LATEST)),
            channel: (string) ($data['channel'] ?? 'release'),
            minimumAgeDays: (int) ($data['minimum_age_days'] ?? 3),
            window: ($data['window'] ?? null) ?: null,
            timezone: (string) (($data['timezone'] ?? null) ?: 'UTC'),
            onlyWhenEmpty: (bool) ($data['only_when_empty'] ?? true),
            keep: array_values($data['keep'] ?? []),
            startTimeoutMinutes: (int) ($data['start_timeout_minutes'] ?? 20),
            requireServerPack: (bool) ($data['require_server_pack'] ?? true),
        );
    }

    /** Modrinth packs mark client-only files, so only CurseForge needs a separate server pack. */
    public function accepts(PackVersion $version): bool
    {
        return $this->provider !== 'curseforge' || !$this->requireServerPack || $version->serverPackId !== null;
    }

    public function isPinned(): bool
    {
        return $this->version !== self::LATEST;
    }

    public function windowIsOpen(DateTimeImmutable $now): bool
    {
        if ($this->window === null) {
            return true;
        }

        [$from, $to] = self::parseWindow($this->window);
        $local = $now->setTimezone(new DateTimeZone($this->timezone));
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');

        return $from < $to
            ? $minute >= $from && $minute < $to
            : $minute >= $from || $minute < $to;
    }

    /** @return array{int, int} minutes since midnight */
    private static function parseWindow(string $window): array
    {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/', $window, $m)) {
            throw new InvalidArgumentException("Update window '{$window}' is not HH:MM-HH:MM.");
        }

        $from = (int) $m[1] * 60 + (int) $m[2];
        $to = (int) $m[3] * 60 + (int) $m[4];
        if ($from === $to) {
            throw new InvalidArgumentException("Update window '{$window}' is empty.");
        }

        return [$from, $to];
    }

    private static function isSafePath(mixed $path): bool
    {
        if (!is_string($path) || $path === '' || str_starts_with($path, '/') || strpbrk($path, "\\\0") !== false) {
            return false;
        }

        foreach (explode('/', $path) as $part) {
            if (in_array($part, ['', '.', '..'], true)) {
                return false;
            }
        }

        // Keeping all of these would leave the old pack in place under the new one.
        return !in_array($path, ['mods', 'libraries', 'config', 'defaultconfigs', 'kubejs', 'scripts'], true);
    }
}
