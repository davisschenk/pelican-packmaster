<?php

namespace Cosmii02\ModpackManager\Support;

final class PackDecision
{
    private function __construct(
        public readonly ?PackVersion $target,
        public readonly ?string $approvalReason,
    ) {}

    public static function none(): self
    {
        return new self(null, null);
    }

    public static function update(PackVersion $target): self
    {
        return new self($target, null);
    }

    public static function needsApproval(PackVersion $target, string $reason): self
    {
        return new self($target, $reason);
    }

    /**
     * @param  PackVersion[]  $versions
     * @param  string[]  $rejected  versions that were already tried and rolled back
     */
    public static function make(
        PackPolicy $policy,
        PackVersion $installed,
        array $versions,
        array $rejected,
        \DateTimeImmutable $now,
    ): self {
        if ($policy->isPinned()) {
            return self::pinned($policy, $installed, $versions, $rejected);
        }

        $publishedBefore = $now->modify("-{$policy->minimumAgeDays} days");
        $candidates = array_filter($versions, fn (PackVersion $v) => $v->date > $installed->date
            && $v->id !== $installed->id
            && $v->date <= $publishedBefore
            && $v->stability <= PackPolicy::CHANNELS[$policy->channel]
            && $policy->accepts($v)
            && !in_array($v->id, $rejected, true));
        usort($candidates, fn (PackVersion $a, PackVersion $b) => $b->date <=> $a->date);

        foreach ($candidates as $candidate) {
            if ($candidate->isCompatibleWith($installed)) {
                return self::update($candidate);
            }
        }

        return $candidates
            ? self::needsApproval($candidates[0], 'It changes the Minecraft version or mod loader, which can permanently convert the world.')
            : self::none();
    }

    /**
     * @param  PackVersion[]  $versions
     * @param  string[]  $rejected
     */
    private static function pinned(PackPolicy $policy, PackVersion $installed, array $versions, array $rejected): self
    {
        if ($installed->is($policy->version)) {
            return self::none();
        }

        foreach ($versions as $version) {
            if (!$version->is($policy->version)) {
                continue;
            }
            if ($version->id === $installed->id || in_array($version->id, $rejected, true)) {
                return self::none();
            }
            if (!$policy->accepts($version)) {
                throw new \RuntimeException("{$version->label} has no server pack. Pin another version, or allow building the server from the client pack.");
            }

            return $version->date < $installed->date
                ? self::needsApproval($version, 'It is older than the installed version, and worlds rarely survive a downgrade.')
                : self::update($version);
        }

        throw new \RuntimeException("Pinned version {$policy->version} does not exist for project {$policy->project}.");
    }
}
