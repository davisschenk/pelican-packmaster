<?php

namespace Cosmii02\ModpackManager\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Models\Server;
use Closure;
use Cosmii02\ModpackManager\Models\ModpackInstall;
use Cosmii02\ModpackManager\Models\PackUpdate;
use Cosmii02\ModpackManager\Models\StoredPackPolicy;
use Cosmii02\ModpackManager\Services\PackPlanner;
use Cosmii02\ModpackManager\Services\PackPolicies;
use Cosmii02\ModpackManager\Support\PackPolicy;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Throwable;

class PackUpdatesPage extends Page
{
    private const MINIMUM_BACKUPS = 2;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path';

    protected static ?string $navigationLabel = 'Pack updates';

    protected static ?string $title = 'Pack updates';

    protected static ?string $slug = 'pack-updates';

    protected string $view = 'packmaster::filament.server.pages.pack-updates-page';

    public static function getNavigationSort(): ?int
    {
        return (int) config('packmaster.navigation_sort', 50) + 2;
    }

    public static function canAccess(): bool
    {
        return ModpackBrowserPage::canAccess();
    }

    /** The panel draws actions as bare icons by default; these need their labels. */
    protected function getHeaderActions(): array
    {
        $server = $this->server();
        $pending = $this->pendingUpdate();
        $declared = $this->isDeclared();

        return [
            Action::make('check')
                ->label('Check now')
                ->icon('tabler-refresh')
                ->button()
                ->color('gray')
                ->visible($this->policy() !== null)
                ->action(fn () => $this->attempt(fn () => app(PackPlanner::class)->check($server))),
            Action::make('approve')
                ->label('Approve update')
                ->icon('tabler-check')
                ->button()
                ->visible($pending !== null && !$pending->approved)
                ->requiresConfirmation()
                ->modalDescription("{$pending?->approval_reason} A backup is taken first, but anything built after the update is lost if you go back.")
                ->action(fn () => $this->attempt(function () use ($pending) {
                    app(PackPlanner::class)->approve($pending);

                    return 'Approved. It installs at the next opportunity.';
                })),
            Action::make('settings')
                ->label('Update settings')
                ->icon('tabler-settings')
                ->button()
                ->color('gray')
                ->visible(!$declared && PackPolicies::installed($server) !== null)
                ->fillForm(fn () => ['enabled' => $this->policy() !== null] + (StoredPackPolicy::firstWhere('server_id', $server->id)?->settings ?? []) + [
                    'channel' => 'release',
                    'minimum_age_days' => 3,
                    'timezone' => 'UTC',
                    'only_when_empty' => true,
                    'keep' => [],
                    'start_timeout_minutes' => 20,
                    'require_server_pack' => true,
                ])
                ->schema([
                    Toggle::make('enabled')->label('Update automatically'),
                    Select::make('channel')->options(['release' => 'Releases', 'beta' => 'Betas', 'alpha' => 'Alphas'])->required(),
                    TextInput::make('minimum_age_days')->label('Wait this many days after a release')->numeric()->minValue(0)->maxValue(90)->required(),
                    TextInput::make('window')->label('Only between')->placeholder('04:00-06:00')->helperText('Leave empty for any time.'),
                    Select::make('timezone')->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))->searchable()->required(),
                    Toggle::make('only_when_empty')->label('Only when nobody is playing'),
                    Toggle::make('require_server_pack')
                        ->label('Only versions with a server pack')
                        ->helperText('Without one, the server is built from the client pack, which can include mods that stop it from starting.')
                        ->visible(PackPolicies::installed($server)?->provider === 'curseforge'),
                    TagsInput::make('keep')->label('Files to keep')->placeholder('config/example.json')->helperText('Pack settings you changed yourself. The world, server.properties and player lists are always kept.'),
                    TextInput::make('start_timeout_minutes')->label('Minutes to wait for the server to start')->numeric()->minValue(1)->maxValue(120)->required(),
                ])
                ->action(fn (array $data) => $this->attempt(fn () => $this->saveSettings($data))),
        ];
    }

    public function updateNowAction(): Action
    {
        return Action::make('updateNow')
            ->label('Install now')
            ->icon('tabler-download')
            ->button()
            ->requiresConfirmation()
            ->modalDescription('The server restarts now, after a 60 second warning to anyone playing.')
            ->action(fn (array $arguments) => $this->attempt(function () use ($arguments) {
                app(PackPlanner::class)->startNow($this->ownUpdate($arguments, [
                    PackUpdate::AWAITING_APPROVAL, PackUpdate::FAILED, PackUpdate::ROLLED_BACK, PackUpdate::ROLLBACK_FAILED,
                ]));

                return 'Update queued.';
            }));
    }

    public function undoAction(): Action
    {
        return Action::make('undo')
            ->label('Roll back')
            ->icon('tabler-arrow-back-up')
            ->button()
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('This restores the backup from before the update. Everything done in the world since then is lost.')
            ->action(fn (array $arguments) => $this->attempt(function () use ($arguments) {
                abort_unless(user()?->can(SubuserPermission::BackupRestore, $this->server()), 403);
                app(PackPlanner::class)->undo($this->ownUpdate($arguments, [PackUpdate::SUCCEEDED, PackUpdate::ROLLBACK_FAILED]));

                return 'Rollback queued.';
            }));
    }

    public function policy(): ?PackPolicy
    {
        try {
            return app(PackPolicies::class)->for($this->server());
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public function isDeclared(): bool
    {
        return app(PackPolicies::class)->declaredFor($this->server()) !== null;
    }

    public function installed(): ?ModpackInstall
    {
        return PackPolicies::installed($this->server());
    }

    public function pendingUpdate(): ?PackUpdate
    {
        return PackUpdate::where('server_id', $this->server()->id)->where('status', PackUpdate::AWAITING_APPROVAL)->first();
    }

    /** @return Collection<int, PackUpdate> */
    public function history(): Collection
    {
        return PackUpdate::with('backup')->where('server_id', $this->server()->id)
            ->where('status', '!=', PackUpdate::AWAITING_APPROVAL)->latest('id')->limit(20)->get();
    }

    public function lastResult(): ?string
    {
        return PackPlanner::lastResult($this->server());
    }

    private function saveSettings(array $data): string
    {
        abort_if($this->isDeclared(), 403);
        $server = $this->server();

        if (!$data['enabled']) {
            StoredPackPolicy::where('server_id', $server->id)->delete();

            return 'Automatic updates are off.';
        }
        if ($server->backup_limit < self::MINIMUM_BACKUPS) {
            throw new \RuntimeException('This server needs at least 2 backup slots, so an update can always be undone.');
        }

        unset($data['enabled']);
        $install = $this->installed();
        // Throws when a setting is invalid.
        PackPolicy::fromArray(['provider' => $install->provider, 'project' => $install->modpack_id] + $data);
        StoredPackPolicy::updateOrCreate(['server_id' => $server->id], ['settings' => $data]);

        return 'Settings saved.';
    }

    /** @param string[] $statuses */
    private function ownUpdate(array $arguments, array $statuses): PackUpdate
    {
        return PackUpdate::where('server_id', $this->server()->id)->whereIn('status', $statuses)->findOrFail((int) ($arguments['update'] ?? 0));
    }

    /** @param Closure(): string $callback */
    private function attempt(Closure $callback): void
    {
        abort_unless(static::canAccess(), 403);

        try {
            Notification::make()->title($callback())->success()->send();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    private function server(): Server
    {
        /** @var Server */
        return Filament::getTenant();
    }
}
