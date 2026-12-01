<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Data\CompanionConfigData;
use App\Data\CompanionJobData;
use App\Enums\AgentKind;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AgentEventMapper;
use Throwable;

class AgentRunStarter
{
    public const int ACP_PROTOCOL_VERSION = 1;

    public function __construct(
        private readonly KeystoneClient $client,
        private readonly ConfigStore $configStore,
        private readonly AgentDetector $agentDetector,
        private readonly GitRepository $git,
        private readonly AgentEventMapper $eventMapper,
        private readonly Clock $clock,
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
        if ($agentKind !== AgentKind::Antigravity) {
            return $this->failPreLaunch($config, $job->id, $run->id, "Unsupported agent [{$run->agent}]. Only Antigravity is supported.");
        }

        $binaryPath = $this->agentDetector->findBinary($agentKind->toAgentCli());
        if ($binaryPath === null) {
            return $this->failPreLaunch($config, $job->id, $run->id, 'Antigravity CLI binary was not found on PATH.');
        }

        $repoPath = $config->links[$run->projectId] ?? null;
        if ($repoPath === null || ! $this->git->isWorkTree($repoPath)) {
            return $this->failPreLaunch($config, $job->id, $run->id, "Project #{$run->projectId} is not linked to a valid git repository on this computer.");
        }

        $worktreeDir = $this->configStore->dataDirectory()
            .DIRECTORY_SEPARATOR.'worktrees'
            .DIRECTORY_SEPARATOR.'run-'.$run->id;

        try {
            $baseCommit = $this->git->headCommit($repoPath);
            $this->git->createWorktree($repoPath, $run->branchName, $worktreeDir);
        } catch (Throwable $exception) {
            return $this->failPreLaunch($config, $job->id, $run->id, $exception->getMessage());
        }

        $acp = new AcpClient;

        try {
            $acp->start($binaryPath, ['acp', '--disable-telemetry'], $worktreeDir);
            $initRequestId = $acp->sendRequest('initialize', [
                'protocolVersion' => self::ACP_PROTOCOL_VERSION,
                'clientCapabilities' => [
                    'fs' => [
                        'readTextFile' => false,
                        'writeTextFile' => false,
                    ],
                    'terminal' => false,
                ],
            ]);
        } catch (Throwable $exception) {
            $acp->stop();

            return $this->failPreLaunch($config, $job->id, $run->id, "Failed to start ACP process: {$exception->getMessage()}");
        }

        return new ActiveAgentRun(
            runId: $run->id,
            jobId: $job->id,
            branchName: $run->branchName,
            worktreeDir: $worktreeDir,
            baseCommit: $baseCommit,
            prompt: $run->prompt,
            acp: $acp,
            eventMapper: $this->eventMapper,
            client: $this->client,
            git: $this->git,
            clock: $this->clock,
            initialRequestId: $initRequestId,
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
