<?php

namespace Cosmii02\ModpackManager\Console\Commands;

use Cosmii02\ModpackManager\Services\PackPlanner;
use Cosmii02\ModpackManager\Services\PackPolicies;
use Illuminate\Console\Command;

class RunPackUpdatesCommand extends Command
{
    protected $signature = 'packmaster:run-updates';

    protected $description = 'Queue modpack updates that are due';

    public function handle(PackPolicies $policies, PackPlanner $planner): void
    {
        foreach ($policies->servers() as $server) {
            $this->line("{$server->name}: {$planner->check($server)}");
        }
    }
}
