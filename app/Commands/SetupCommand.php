<?php

namespace App\Commands;

use App\Services\ConfigStore;
use App\Services\SetupCommandValidator;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;

class SetupCommand extends Command
{
    protected $signature = 'setup
        {project-id : Keystone project ID}
        {--clear : Remove the setup command for this project}
        {setup-command?* : Setup program and arguments (passed after --)}';

    protected $description = 'Configure, inspect, or clear the per-project worktree setup command';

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
            $this->error("Project #{$projectId} is not linked. Run `keystone-companion link {$projectId} <path>` first.");

            return self::FAILURE;
        }

        $clear = (bool) $this->option('clear');
        /** @var list<string> $commandArgs */
        $commandArgs = array_values(array_map('strval', (array) $this->argument('setup-command')));

        if ($clear && $commandArgs !== []) {
            $this->error('Cannot combine --clear with a setup command.');

            return self::FAILURE;
        }

        if ($clear) {
            $configStore->save($config->withoutSetup($projectId));
            $this->info("Cleared setup command for project #{$projectId}.");

            return self::SUCCESS;
        }

        if ($commandArgs === []) {
            $current = $config->setupFor($projectId);

            if ($current === null) {
                $this->line("No setup command configured for project #{$projectId}.");

                return self::SUCCESS;
            }

            $this->line("Setup for project #{$projectId}: ".$this->formatCommandList($current));

            return self::SUCCESS;
        }

        try {
            $validated = SetupCommandValidator::validate($commandArgs);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $configStore->save($config->withSetup($projectId, $validated));
        $this->info("Saved setup command for project #{$projectId}: ".$this->formatCommandList($validated));

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $command
     */
    private function formatCommandList(array $command): string
    {
        return json_encode($command, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
