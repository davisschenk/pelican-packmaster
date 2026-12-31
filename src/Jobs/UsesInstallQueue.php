<?php

namespace Cosmii02\ModpackManager\Jobs;

trait UsesInstallQueue
{
    private function useInstallQueue(): void
    {
        $connection = config('packmaster.queue_connection');
        $this->onConnection($connection);
        $this->onQueue($connection === 'packmaster' ? 'packmaster' : 'default');
    }
}
