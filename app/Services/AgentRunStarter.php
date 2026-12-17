<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Data\CompanionConfigData;
use App\Data\CompanionJobData;
use App\Enums\AgentKind;
use App\Services\Acp\AcpLauncher;
use App\Services\Acp\AgentEventMapper;
use Throwable;

class AgentRunStarter
{
    public function __construct(
        private readonly KeystoneClient $client,
        private readonly ConfigStore $configStore,
        private readonly AcpLauncher $launcher,
        private readonly GitRepository $git,
        private readonly AgentEventMapper $eventMapper,
        private readonly Clock $clock,
        private readonly WorktreeSetupRunner $worktreeSetup,
    ) {}

    public function start(CompanionConfigData $config, CompanionJobData $job): ?ActiveAgentRun
    {
        $runId = $job->payload['agent_run_id'] ?? null;

        if (! is_numeric($runId) || (int) $runId <= 0) {
            $this->client->failJob($config->server, $config->token, $job->id, 'Missing agent_run_id in job payload.');

            return null;
        }

        $run = $this->client->getRun($config->server, $config->token, (int) $runId);

        $agentKind = AgentKind::tryFrom($run->agent);

        if (! in_array($agentKind, [AgentKind::Antigravity, AgentKind::ClaudeCode, AgentKind::OpenCode, AgentKind::Codex], true)) {
            return $this->failPreLaunch($config, $job->id, $run->id, "Unsupported agent [{$run->agent}]. Only Antigravity, Claude Code, OpenCode and Codex are supported.");
        }

        $binaryPath = $this->launcher->findAllowlistedBinary($agentKind);

        if ($binaryPath === null) {
            return $this->failPreLaunch($config, $job->id, $run->id, $agentKind->missingBinaryMessage());
        }

        $repoPath = $this->launcher->resolveLinkedRepo($config, $run->projectId);
        if ($repoPath === null) {
            return $this->failPreLaunch($config, $job->id, $run->id, "Project #{$run->projectId} is not linked to a valid git repository on this computer.");
        }

        $worktreeDir = $this->configStore->dataDirectory()
            .DIRECTORY_SEPARATOR.'worktrees'
            .DIRECTORY_SEPARATOR.'run-'.$run->id;

        try {
            $baseCommit = $this->git->headCommit($repoPath);
            $this->git->createWorktree($repoPath, $run->branchName, $worktreeDir);
            $setupCommand = $config->setupFor($run->projectId);

            if ($setupCommand !== null) {
                $this->worktreeSetup->run($setupCommand, $worktreeDir, $run->id);
            }

            $started = $this->launcher->startAndInitialize($binaryPath, $worktreeDir, $agentKind->acpArguments());
        } catch (Throwable $exception) {
            return $this->failPreLaunch($config, $job->id, $run->id, $exception->getMessage());
        }

        return new ActiveAgentRun(
            runId: $run->id,
            jobId: $job->id,
            branchName: $run->branchName,
            worktreeDir: $worktreeDir,
            baseCommit: $baseCommit,
            prompt: $run->prompt,
            acp: $started['acp'],
            eventMapper: $this->eventMapper,
            client: $this->client,
            git: $this->git,
            clock: $this->clock,
            initialRequestId: $started['initialRequestId'],
            launcher: $this->launcher,
            acpBinaryPath: $binaryPath,
            agentKind: $agentKind,
        );
    }

    private function failPreLaunch(CompanionConfigData $config, int $jobId, int $runId, string $reason): null
    {
        $this->client->finishRun($config->server, $config->token, $runId, [
            'status' => 'failed',
            'failure_reason' => $reason,
        ]);

        try {
            $this->client->failJob($config->server, $config->token, $jobId, $reason);
        } catch (Throwable) {
            // Best-effort companion job sync after failing the run.
        }

        return null;
    }
}
