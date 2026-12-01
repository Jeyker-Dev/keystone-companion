<?php

namespace App\Commands;

use App\Services\ConfigStore;
use LaravelZero\Framework\Commands\Command;

class UnlinkCommand extends Command
{
    protected $signature = 'unlink
        {project-id : Keystone project ID to unlink}';

    protected $description = 'Remove a local repository link for a Keystone project';

    public function handle(ConfigStore $configStore): int
    {
        $rawProjectId = (string) $this->argument('project-id');

        if (! ctype_digit($rawProjectId) || (int) $rawProjectId <= 0) {
            $this->error('Project ID must be a positive integer.');

            return self::FAILURE;
        }

        $projectId = (int) $rawProjectId;
        $config = $configStore->load();

        if ($config === null) {
            $this->error('This computer is not paired yet. Run `keystone-companion pair` first.');

            return self::FAILURE;
        }

        if (! array_key_exists($projectId, $config->links)) {
            $this->line("Project #{$projectId} is not currently linked.");

            return self::SUCCESS;
        }

        $configStore->save($config->withoutLink($projectId));

        $this->info("Unlinked project #{$projectId}.");

        return self::SUCCESS;
    }
}
