<?php

// Runs the updater against a real panel database and a simulated Wings.
// Usage, as the panel user on a disposable panel: php tests/updater.php /path/to/panel

use App\Models\Allocation;
use App\Models\Backup;
use App\Models\BackupHost;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Models\User;
use Carbon\CarbonImmutable;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Models\PackUpdate;
use Cosmii02\ModpackManager\Models\StoredPackPolicy;
use Cosmii02\ModpackManager\Services\MinecraftPing;
use Cosmii02\ModpackManager\Services\ModpackInstallService;
use Cosmii02\ModpackManager\Services\PackPlanner;
use Cosmii02\ModpackManager\Services\PackVersions;
use Cosmii02\ModpackManager\Support\PackPolicy;
use Cosmii02\ModpackManager\Support\PackVersion;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

chdir($argv[1]);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['packmaster.queue_connection' => 'sync', 'cache.default' => 'array', 'backups.throttles.period' => 0]);
Sleep::fake(syncWithCarbon: true);

/** The parts of Wings the updater uses, with files as path => content. */
class FakeWings
{
    public array $files = [];

    public array $archives = [];

    public string $state = 'running';

    public bool $startWorks = true;

    public bool $backupWorks = true;

    public bool $restoreWorks = true;

    public array $calls = [];

    public function __invoke(Request $request)
    {
        $path = preg_replace('#^/api/servers/[^/]+#', '', parse_url($request->url(), PHP_URL_PATH));
        $data = $request->data();
        $this->calls[] = $request->method() . ' ' . $path . (isset($data['action']) ? " {$data['action']}" : '');

        if ($path === '/power') {
            $this->state = $data['action'] === 'start' && $this->startWorks ? 'running' : 'offline';
        } elseif ($path === '/files/list-directory') {
            return $this->list(trim($data['directory'], '/'));
        } elseif ($path === '/files/delete') {
            if (!$data['files']) {
                return Http::response(['error' => 'No files were specified for deletion.'], 422);
            }
            foreach ($data['files'] as $file) {
                $this->move($file, null);
            }
        } elseif ($path === '/files/rename') {
            foreach ($data['files'] as $file) {
                $this->move($file['from'], $file['to']);
            }
        } elseif ($path === '/files/contents') {
            return isset($this->files[trim($data['file'], '/')]) ? Http::response($this->files[trim($data['file'], '/')]) : Http::response([], 404);
        } elseif ($path === '/backup') {
            $this->archives[$data['uuid']] = $this->files;
            Backup::where('uuid', $data['uuid'])->update(['completed_at' => now(), 'is_successful' => $this->backupWorks]);
        } elseif (preg_match('#^/backup/([^/]+)/restore$#', $path, $m)) {
            if (!$data['truncate_directory']) {
                throw new RuntimeException('restore must truncate');
            }
            $this->files = $this->restoreWorks ? $this->archives[$m[1]] : [];
            $backup = Backup::firstWhere('uuid', $m[1]);
            $backup->server->update(['status' => null]);
            App\Facades\Activity::event($this->restoreWorks ? 'server:backup.restore-complete' : 'server:backup.restore-failed')->subject($backup, $backup->server)->log();
        } elseif ($path === '' && $request->method() === 'GET') {
            return Http::response(['state' => $this->state]);
        }

        return Http::response([], 204);
    }

    private function list(string $directory)
    {
        $prefix = $directory === '' ? '' : "{$directory}/";
        $names = [];
        foreach (array_keys($this->files) as $file) {
            if (str_starts_with($file, $prefix)) {
                $names[explode('/', substr($file, strlen($prefix)))[0]] = str_contains(substr($file, strlen($prefix)), '/');
            }
        }

        return $names || $directory === ''
            ? Http::response(array_map(fn ($name, $dir) => ['name' => (string) $name, 'directory' => $dir], array_keys($names), $names))
            : Http::response(['error' => 'not found'], 404);
    }

    private function move(string $from, ?string $to): void
    {
        foreach ($this->files as $file => $content) {
            if ($file === $from || str_starts_with($file, "{$from}/")) {
                unset($this->files[$file]);
                if ($to !== null) {
                    $this->files[$to . substr($file, strlen($from))] = $content;
                }
            }
        }
    }
}

class FakePing extends MinecraftPing
{
    public ?int $players = 0;

    public function __construct(private FakeWings $wings) {}

    public function playersOnline(Server $server): ?int
    {
        return $this->wings->state === 'running' ? $this->players : null;
    }
}

class FakeVersions extends PackVersions
{
    public array $list = [];

    public function for(PackPolicy $policy): array
    {
        return $this->list;
    }

    public function pinned(PackPolicy $policy, array $versions): ?PackVersion
    {
        return $this->find($policy, $policy->version, $versions);
    }

    public function project(PackPolicy $policy): array
    {
        return ['id' => $policy->project, 'name' => 'Test Pack', 'icon' => null];
    }
}

class FakeInstaller extends ModpackInstallService
{
    public ?string $failure = null;

    public function __construct(private FakeWings $wings, private int $newEgg) {}

    public function install(ModpackInstall $record, array $options = [], array $spec = []): void
    {
        $version = $spec['version_id'];
        $this->wings->files["mods/pack-{$version}.jar"] = $version;
        if ($this->failure) {
            throw new RuntimeException($this->failure);
        }
        $this->wings->files['config/pack.toml'] = $version;
        $this->wings->files['config/tuned.toml'] = 'pack default';
        $this->wings->files['server.properties'] = 'pack default';
        $record->server->forceFill(['egg_id' => $this->newEgg, 'startup' => "run {$version}"])->save();
        ServerVariable::where('server_id', $record->server_id)->delete();
        $record->update(['status' => 'installed']);
    }
}

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        echo "FAIL {$name}\n  expected " . json_encode($expected) . "\n  got      " . json_encode($actual) . "\n";
    }
}

$user = User::query()->first() ?? tap(new User(), fn ($u) => $u->forceFill([
    'uuid' => Str::uuid()->toString(), 'username' => 'tester', 'email' => 'tester@example.com', 'password' => bcrypt('secret'), 'language' => 'en', 'timezone' => 'UTC',
])->save());
$node = tap(new Node(), fn ($n) => $n->forceFill([
    'uuid' => Str::uuid()->toString(), 'name' => 'node', 'fqdn' => 'wings.test', 'scheme' => 'http', 'memory' => 0, 'disk' => 0, 'cpu' => 0,
    'daemon_token_id' => Str::random(Node::DAEMON_TOKEN_ID_LENGTH), 'daemon_token' => Str::random(Node::DAEMON_TOKEN_LENGTH), 'daemon_base' => '/data',
])->save());
BackupHost::query()->doesntHave('nodes')->firstOr(fn () => tap(new BackupHost(), fn ($h) => $h->forceFill(['name' => 'wings', 'schema' => 'wings'])->save()));
[$oldEgg, $newEgg] = array_map(fn ($name) => tap(new Egg(), fn ($e) => $e->forceFill([
    'uuid' => Str::uuid()->toString(), 'author' => 'a@example.com', 'name' => $name, 'tags' => ['minecraft'], 'features' => [], 'docker_images' => ['java' => 'java:21'],
    'file_denylist' => [], 'startup_commands' => ['Default' => 'java'], 'config_files' => '{}', 'config_startup' => '{}', 'config_logs' => '{}', 'config_stop' => 'stop',
])->save()), ['old', 'new']);
$variable = $oldEgg->variables()->create(['name' => 'Secret', 'description' => '', 'env_variable' => 'SECRET', 'default_value' => '', 'user_viewable' => false, 'user_editable' => false, 'rules' => ['string']]);

$port = 26000;
/** A fresh server on version 1 of the pack, plus everything around it. */
$scenario = function (array $settings = []) use ($user, $node, $oldEgg, $newEgg, $variable, &$port): object {
    Cache::flush();
    CarbonImmutable::setTestNow();
    Carbon\Carbon::setTestNow();
    // The factory keeps earlier stubs, so start each scenario with a new one.
    app()->forgetInstance(Illuminate\Http\Client\Factory::class);
    Http::clearResolvedInstances();

    $port++;
    $allocation = tap(new Allocation(), fn ($a) => $a->forceFill(['node_id' => $node->id, 'ip' => '127.0.0.1', 'port' => $port])->save());
    $server = tap(new Server(), fn ($s) => $s->forceFill([
        'uuid' => $uuid = Str::uuid()->toString(), 'uuid_short' => substr($uuid, 0, 8), 'name' => "server {$port}", 'description' => '', 'status' => null, 'node_id' => $node->id, 'owner_id' => $user->id,
        'memory' => 1024, 'swap' => 0, 'disk' => 0, 'io' => 500, 'cpu' => 0, 'oom_killer' => true, 'allocation_id' => $allocation->id, 'egg_id' => $oldEgg->id,
        'startup' => 'run 1', 'image' => 'java:21', 'skip_scripts' => false, 'backup_limit' => 2, 'database_limit' => 0, 'allocation_limit' => 0, 'installed_at' => now(),
    ])->save());
    $allocation->forceFill(['server_id' => $server->id])->save();
    ServerVariable::create(['server_id' => $server->id, 'variable_id' => $variable->id, 'variable_value' => 'hunter2']);
    ModpackInstall::create(['server_id' => $server->id, 'provider' => 'modrinth', 'modpack_id' => 'pack', 'modpack_name' => 'Test Pack', 'modpack_version' => 'v1', 'version_id' => '1', 'status' => 'installed']);
    StoredPackPolicy::create(['server_id' => $server->id, 'settings' => $settings + ['keep' => ['config/tuned.toml', 'mods/extra.jar']]]);

    $wings = new FakeWings();
    $wings->files = [
        'world/level.dat' => 'my world', 'server.properties' => 'my motd', 'config/pack.toml' => '1', 'config/stale.toml' => '1',
        'config/tuned.toml' => 'my tuning', 'kubejs/old.js' => '1', 'mods/extra.jar' => 'extra',
    ];
    Http::fake($wings(...));
    $versions = new FakeVersions();
    $versions->list = [
        new PackVersion('1', 'v1', now()->subDays(40)->toDateTimeImmutable(), 1, ['1.20.1'], ['forge']),
        new PackVersion('2', 'v2', now()->subDays(20)->toDateTimeImmutable(), 1, ['1.20.1'], ['forge'], url: 'https://example.com/2'),
    ];
    $installer = new FakeInstaller($wings, $newEgg->id);
    app()->instance(PackVersions::class, $versions);
    app()->instance(MinecraftPing::class, $ping = new FakePing($wings));
    app()->instance(ModpackInstallService::class, $installer);

    return new class($server, $wings, $versions, $installer, $ping)
    {
        public function __construct(public Server $server, public FakeWings $wings, public FakeVersions $versions, public FakeInstaller $installer, public FakePing $ping) {}

        public function check(): string
        {
            $result = app(PackPlanner::class)->check($this->server->refresh());
            if (getenv('VERBOSE')) {
                echo "  note: {$result}\n";
            }

            return $result;
        }

        public function update(): ?PackUpdate
        {
            return PackUpdate::where('server_id', $this->server->id)->latest('id')->first();
        }

        public function installed(): ?string
        {
            return ModpackInstall::where('server_id', $this->server->id)->where('status', 'installed')->latest('id')->value('version_id');
        }

        public function config(): array
        {
            $server = $this->server->refresh();

            return [$server->egg->name, $server->startup, ServerVariable::where('server_id', $server->id)->pluck('variable_value')->all(), $server->status];
        }
    };
};
$original = ['old', 'run 1', ['hunter2'], null];

// A normal update keeps the world and the operator's files, and drops the old pack's.
$s = $scenario();
$s->check();
check('update succeeds', ['succeeded', null], [$s->update()->status, $s->update()->error]);
check('update is recorded', '2', $s->installed());
ksort($s->wings->files);
check('update leaves the right files', [
    'config/pack.toml' => '2', 'config/tuned.toml' => 'my tuning', 'mods/extra.jar' => 'extra', 'mods/pack-2.jar' => '2', 'server.properties' => 'my motd', 'world/level.dat' => 'my world',
], $s->wings->files);
check('server runs after update', 'running', $s->wings->state);
$power = array_values(array_filter($s->wings->calls, fn ($c) => preg_match('#^POST /(power|backup)#', $c)));
check('server is stopped before the backup', ['POST /power stop', 'POST /backup', 'POST /power start'], $power);
check('then up to date', 'Up to date.', $s->check());

// The world changes after the update, then a person rolls back.
$s->wings->files['world/level.dat'] = 'newer world';
app(PackPlanner::class)->undo($s->update());
check('undo', ['rolled_back', '1', 'my world', $original], [$s->update()->status, $s->installed(), $s->wings->files['world/level.dat'], $s->config()]);
check('undone version is not reinstalled', 'Up to date.', $s->check());

// A pack that does not boot is undone completely and not tried again.
$s = $scenario();
$before = $s->wings->files;
$s->wings->startWorks = false;
$s->check();
check('broken pack with a dead server needs attention', 'rollback_failed', $s->update()->status);
check('broken pack files are restored', $before, $s->wings->files);
check('automation stops', true, str_starts_with($s->check(), 'Problem: The last rollback failed'));

$s = $scenario();
$before = $s->wings->files;
$s->wings->state = 'offline';
$s->wings->startWorks = false;
$s->check();
check('broken pack is rolled back', ['rolled_back', '1', $original, 'offline'], [$s->update()->status, $s->installed(), $s->config(), $s->wings->state]);
check('rolled back files match exactly', $before, $s->wings->files);
check('rolled back version is not retried', 'Up to date.', $s->check());

// The server runs but never answers.
$s = $scenario(['only_when_empty' => false]);
$s->ping->players = null;
$s->wings->state = 'offline';
$s->check();
check('hung server is rolled back', 'rolled_back', $s->update()->status);

$s = $scenario();
$before = $s->wings->files;
$s->installer->failure = 'download failed';
$s->check();
check('failed install is rolled back', ['rolled_back', 'download failed', $before, 'running'], [$s->update()->status, $s->update()->error, $s->wings->files, $s->wings->state]);

$s = $scenario();
$before = $s->wings->files;
$s->wings->backupWorks = false;
$s->check();
check('failed backup changes nothing', ['failed', $before, 'running', $original], [$s->update()->status, $s->wings->files, $s->wings->state, $s->config()]);
check('failed backup waits before retrying', true, str_contains($s->check(), 'Trying again tomorrow'));

$s = $scenario();
$s->installer->failure = 'download failed';
$s->wings->restoreWorks = false;
$s->check();
check('failed restore is reported', 'rollback_failed', $s->update()->status);

$s = $scenario();
$s->ping->players = 3;
check('waits for players', 'v2 is waiting for players to leave.', $s->check());
$s->ping->players = null;
check('unknown player count is not empty', true, str_contains($s->check(), 'did not report'));
check('nothing started', null, $s->update());

$s = $scenario();
$s->wings->state = 'offline';
$s->check();
check('idle server is stopped again', ['succeeded', 'offline'], [$s->update()->status, $s->wings->state]);

$s = $scenario();
$s->versions->list[1] = new PackVersion('2', 'v2', now()->subDays(20)->toDateTimeImmutable(), 1, ['1.21.1'], ['neoforge'], url: 'https://example.com/2');
check('new minecraft needs approval', 'v2 needs approval.', $s->check());
$s->check();
check('approval is requested once', 1, PackUpdate::where('server_id', $s->server->id)->count());
app(PackPlanner::class)->approve($s->update());
$s->check();
check('approved update runs', ['succeeded', '2'], [$s->update()->status, $s->installed()]);

// Making room for a backup only ever deletes our own.
$s = $scenario();
$host = BackupHost::query()->first();
foreach (['mine', 'Packmaster: before v1'] as $name) {
    Backup::forceCreate(['server_id' => $s->server->id, 'uuid' => Str::uuid()->toString(), 'name' => $name, 'ignored_files' => [], 'backup_host_id' => $host->id, 'is_successful' => true, 'completed_at' => now(), 'bytes' => 1]);
}
$s->check();
check('own backup is rotated', ['Packmaster: before v2', 'mine'], $s->server->backups()->pluck('name')->sort()->values()->all());
$s = $scenario();
foreach (['mine', 'also mine'] as $name) {
    Backup::forceCreate(['server_id' => $s->server->id, 'uuid' => Str::uuid()->toString(), 'name' => $name, 'ignored_files' => [], 'backup_host_id' => $host->id, 'is_successful' => true, 'completed_at' => now(), 'bytes' => 1]);
}
$s->check();
check('other backups are never deleted', ['failed', 2], [$s->update()->status, $s->server->backups()->count()]);

// The host reboots halfway through an install.
$s = $scenario();
$before = $s->wings->files;
$s->check();
$s->update()->update(['status' => PackUpdate::INSTALLING, 'worker' => ['host' => gethostname(), 'boot' => 'earlier', 'pid' => 1]]);
$s->wings->files = ['half' => 'installed'];
check('interrupted update is recovered', 'Recovering an interrupted update.', $s->check());
check('interrupted update is rolled back', ['rolled_back', '1', $before, $original], [$s->update()->status, $s->installed(), $s->wings->files, $s->config()]);

// The page renders for the owner, with history.
$app->make('auth')->guard()->setUser($s->server->user);
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create("/server/{$s->server->uuid_short}/pack-updates"));
check('page renders', 200, $response->getStatusCode());
check('page shows history', true, str_contains((string) $response->getContent(), 'Rolled back'));

// Settings are validated before they are saved.
Filament\Facades\Filament::setCurrentPanel('server');
Filament\Facades\Filament::setTenant($s->server->refresh());
$saveWindow = function (string $window) use ($s): mixed {
    Livewire\Livewire::test(Cosmii02\ModpackManager\Filament\Server\Pages\PackUpdatesPage::class)
        ->call('mountAction', 'settings')
        ->set('mountedActions.0.data.window', $window)
        ->call('callMountedAction');

    return StoredPackPolicy::firstWhere('server_id', $s->server->id)->settings['window'] ?? null;
};
check('good window is saved', '04:00-06:00', $saveWindow('04:00-06:00'));
check('bad window is refused', '04:00-06:00', $saveWindow('4 to 6'));

// A policy declared outside the panel wins, and the egg's variables identify the pack.
$s = $scenario();
StoredPackPolicy::where('server_id', $s->server->id)->delete();
ModpackInstall::where('server_id', $s->server->id)->delete();
foreach (['PROJECT_ID' => '77', 'VERSION_ID' => '901'] as $name => $value) {
    $eggVariable = $oldEgg->variables()->create(['name' => $name, 'description' => '', 'env_variable' => $name, 'default_value' => '', 'user_viewable' => true, 'user_editable' => true, 'rules' => ['string']]);
    ServerVariable::create(['server_id' => $s->server->id, 'variable_id' => $eggVariable->id, 'variable_value' => $value]);
}
$s->server->forceFill(['external_id' => 'nix:test'])->save();
$s->versions->list = [
    new PackVersion('1', 'v1', now()->subDays(40)->toDateTimeImmutable(), 1, ['1.20.1'], ['forge'], serverPackId: '901'),
    new PackVersion('2', 'v2', now()->subDay()->toDateTimeImmutable(), 1, ['1.20.1'], ['forge'], serverPackId: '902'),
];
file_put_contents($file = tempnam(sys_get_temp_dir(), 'policies'), json_encode(['nix:test' => ['provider' => 'curseforge', 'project' => '77', 'version' => '901']]));
config(['packmaster.policies_file' => $file]);
check('declared pack is adopted from the egg', ['Up to date.', '1'], [$s->check(), $s->installed()]);
check('adopting starts nothing', null, $s->update());

// Pinning a version without a server pack stops with a reason, before anything changes.
$s->versions->list[] = new PackVersion('3', 'v3', now()->subDays(5)->toDateTimeImmutable(), 1, ['1.20.1'], ['forge']);
file_put_contents($file, json_encode(['nix:test' => ['provider' => 'curseforge', 'project' => '77', 'version' => '3']]));
app()->forgetInstance(PackPlanner::class);
check('pinned version without a server pack is refused', true, str_starts_with($s->check(), 'Problem: v3 has no server pack.'));
check('refusing starts nothing', null, $s->update());

// A real status request over TCP.
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = explode(':', stream_socket_get_name($listener, false));
if (($child = pcntl_fork()) === 0) {
    $client = stream_socket_accept($listener);
    $handshake = fread($client, 1024);
    $json = json_encode(['players' => ['online' => 7], 'description' => str_repeat('x', 300)]);
    $varInt = fn (int $n) => $n < 128 ? chr($n) : chr($n & 127 | 128) . chr($n >> 7);
    $body = "\0" . $varInt(strlen($json)) . $json;
    fwrite($client, str_ends_with($handshake, "\x01\x01\x00") ? $varInt(strlen($body)) . $body : 'bad handshake');
    fclose($client);
    posix_kill(getmypid(), SIGKILL);
}
check('ping reads the player count', 7, (new MinecraftPing())->status('127.0.0.1', (int) $address[1])['players']['online'] ?? null);
pcntl_waitpid($child, $status);
fclose($listener);
check('ping handles a closed port', null, (new MinecraftPing())->status('127.0.0.1', (int) $address[1]));

echo $failures ? "{$failures} failed\n" : "updater tests passed\n";
exit($failures ? 1 : 0);
