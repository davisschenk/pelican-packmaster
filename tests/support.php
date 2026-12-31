<?php

// Plain PHP so it runs without a panel: php tests/support.php

use Cosmii02\ModpackManager\Support\PackDecision;
use Cosmii02\ModpackManager\Support\PackPolicy;
use Cosmii02\ModpackManager\Support\PackVersion;

foreach (['PackPolicy', 'PackVersion', 'PackDecision'] as $class) {
    require __DIR__ . "/../src/Support/{$class}.php";
}

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        echo "FAIL {$name}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
    }
}
function throws(string $name, Closure $callback): void
{
    try {
        $callback();
    } catch (InvalidArgumentException|RuntimeException) {
        return;
    }
    check($name, 'exception', 'none');
}

$at = fn (string $time) => new DateTimeImmutable($time);
$v = fn (string $id, string $date, array $mc = ['1.20.1'], array $loaders = ['forge'], int $stability = 1) => new PackVersion($id, "v{$id}", $at($date), $stability, $mc, $loaders, serverPackId: "s{$id}");
$policy = fn (array $data = []) => PackPolicy::fromArray($data + ['provider' => 'modrinth', 'project' => 'pack']);
$now = $at('2026-06-30');
$one = $v('1', '2026-06-01');
$decide = function (array $versions, array $data = [], array $rejected = []) use ($policy, $one, $now): array {
    $decision = PackDecision::make($policy($data), $one, $versions, $rejected, $now);

    return [$decision->target?->id, $decision->approvalReason !== null];
};

check('up to date', [null, false], $decide([$one]));
check('newest wins', ['3', false], $decide([$one, $v('2', '2026-06-10'), $v('3', '2026-06-20')]));
check('older is ignored', [null, false], $decide([$one, $v('0', '2026-05-01')]));
check('too new waits', ['2', false], $decide([$one, $v('2', '2026-06-10'), $v('3', '2026-06-29')]));
check('no minimum age', ['3', false], $decide([$one, $v('3', '2026-06-29')], ['minimum_age_days' => 0]));
check('beta ignored', [null, false], $decide([$one, $v('2', '2026-06-10', stability: 2)]));
check('beta channel', ['2', false], $decide([$one, $v('2', '2026-06-10', stability: 2)], ['channel' => 'beta']));
check('alpha is not beta', [null, false], $decide([$one, $v('2', '2026-06-10', stability: 3)], ['channel' => 'beta']));
check('rejected is skipped', ['2', false], $decide([$one, $v('2', '2026-06-10'), $v('3', '2026-06-20')], [], ['3']));
check('minecraft change needs approval', ['2', true], $decide([$one, $v('2', '2026-06-10', ['1.21.1'])]));
check('loader change needs approval', ['2', true], $decide([$one, $v('2', '2026-06-10', loaders: ['neoforge'])]));
check('missing loader is fine', ['2', false], $decide([$one, $v('2', '2026-06-10', loaders: [])]));
check('missing minecraft needs approval', ['2', true], $decide([$one, $v('2', '2026-06-10', [])]));
check('compatible beats newer incompatible', ['2', false], $decide([$one, $v('2', '2026-06-10'), $v('3', '2026-06-20', ['1.21.1'])]));
check('pinned upgrade', ['2', false], $decide([$one, $v('2', '2026-06-29', ['1.21.1'])], ['version' => '2']));
check('pinned by server pack', ['2', false], $decide([$one, $v('2', '2026-06-10')], ['version' => 's2']));
check('pinned already installed', [null, false], $decide([$one], ['version' => 's1']));
check('pinned downgrade needs approval', ['0', true], $decide([$one, $v('0', '2026-05-01')], ['version' => '0']));
check('pinned rejected', [null, false], $decide([$one, $v('2', '2026-06-10')], ['version' => '2'], ['2']));
throws('pinned missing', fn () => $decide([$one], ['version' => '9']));

$bare = new PackVersion('4', 'v4', $at('2026-06-25'), 1, ['1.20.1'], ['forge']);
$curseforge = ['provider' => 'curseforge', 'project' => '77'];
check('no server pack is skipped', ['2', false], $decide([$one, $v('2', '2026-06-10'), $bare], $curseforge));
check('server pack is optional', ['4', false], $decide([$one, $bare], $curseforge + ['require_server_pack' => false]));
check('modrinth has no server packs', ['4', false], $decide([$one, $bare]));
throws('pinned without a server pack', fn () => $decide([$one, $bare], $curseforge + ['version' => '4']));

$file = fn (int $id, array $data = []) => $data + ['id' => $id, 'displayName' => "f{$id}", 'fileDate' => '2026-06-01', 'isServerPack' => false, 'serverPackFileId' => null, 'parentProjectFileId' => null, 'alternateFileId' => null];
$listed = PackVersion::listFromCurseForge([
    $file(1, ['serverPackFileId' => 11]), $file(2), $file(3), $file(22, ['isServerPack' => true, 'parentProjectFileId' => 2]),
]);
check('server packs are linked from either side', [['1', '11'], ['2', '22'], ['3', null]], array_map(fn ($version) => [$version->id, $version->serverPackId], $listed));

$open = fn (string $window, string $time, string $zone = 'UTC') => $policy(['window' => $window, 'timezone' => $zone])->windowIsOpen($at($time));
check('window open', true, $open('04:00-06:00', '2026-01-01 04:00'));
check('window end is exclusive', false, $open('04:00-06:00', '2026-01-01 06:00'));
check('window over midnight', true, $open('23:00-02:00', '2026-01-01 01:30'));
check('window over midnight closed', false, $open('23:00-02:00', '2026-01-01 12:00'));
check('window uses timezone', true, $open('04:00-06:00', '2026-01-01 11:30', 'America/Denver'));
check('no window', true, $policy()->windowIsOpen($now));

foreach (['../x', '/etc', 'a/../b', '', 'mods', 'a//b'] as $path) {
    throws("keep {$path}", fn () => $policy(['keep' => [$path]]));
}
$policy(['keep' => ['config/ftbbackups.json', 'mods/extra.jar']]);
throws('bad window', fn () => $policy(['window' => '4-6']));
throws('bad provider', fn () => PackPolicy::fromArray(['provider' => 'ftb', 'project' => '1']));
throws('curseforge slug', fn () => PackPolicy::fromArray(['provider' => 'curseforge', 'project' => 'star-technology']));

echo $failures ? "{$failures} failed\n" : "support tests passed\n";
exit($failures ? 1 : 0);
