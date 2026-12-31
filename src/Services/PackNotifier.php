<?php

namespace Cosmii02\ModpackManager\Services;

use App\Models\Server;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Tells the server owner in the panel and, when configured, an ntfy topic. */
class PackNotifier
{
    public function success(Server $server, string $title, string $body): void
    {
        $this->send($server, $title, $body, 'success', 'default');
    }

    public function warning(Server $server, string $title, string $body): void
    {
        $this->send($server, $title, $body, 'warning', 'default');
    }

    public function failure(Server $server, string $title, string $body): void
    {
        $this->send($server, $title, $body, 'danger', 'high');
    }

    private function send(Server $server, string $title, string $body, string $status, string $priority): void
    {
        try {
            if ($server->user) {
                Notification::make()->title("{$server->name}: {$title}")->body($body)->status($status)
                    ->sendToDatabase($server->user, isEventDispatched: true);
            }
        } catch (Throwable $e) {
            report($e);
        }

        $url = config('packmaster.ntfy_url');
        if (!$url) {
            return;
        }

        try {
            Http::withToken((string) config('packmaster.ntfy_token'))
                ->timeout(10)
                ->withHeaders(['Priority' => $priority, 'Tags' => 'video_game'])
                ->withQueryParameters(['title' => "{$server->name}: {$title}"])
                ->withBody($body, 'text/plain')
                ->post($url)
                ->throw();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
