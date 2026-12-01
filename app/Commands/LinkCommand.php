<?php

namespace App\Commands;

use App\Services\ConfigStore;
use App\Services\GitRepository;
use LaravelZero\Framework\Commands\Command;

class LinkCommand extends Command
{
    protected $signature = 'link
        {project-id : Keystone project ID}
        {path : Local path to the git repository}';

    protected $description = 'Link a Keystone project ID to a local git repository path';

    public function handle(ConfigStore $configStore, GitRepository $git): int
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

        $rawPath = (string) $this->argument('path');
        $resolvedPath = realpath($rawPath);

        if ($resolvedPath === false || ! is_dir($resolvedPath)) {
            $this->error("Directory [{$rawPath}] does not exist.");

            return self::FAILURE;
        }

        if (! $git->isWorkTree($resolvedPath)) {
            $this->error("Directory [{$resolvedPath}] is not a valid git repository.");

            return self::FAILURE;
        }

        $configStore->save($config->withLink($projectId, $resolvedPath));

        $this->info("Linked project #{$projectId} -> {$resolvedPath}");

        return self::SUCCESS;
    }
}
