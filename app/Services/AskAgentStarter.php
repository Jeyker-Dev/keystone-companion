<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Data\CompanionConfigData;
use App\Data\CompanionJobData;
use App\Enums\AgentKind;
use App\Exceptions\JobNotFoundException;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpLauncher;
use App\Services\Acp\AgentEventMapper;
use Throwable;

class AskAgentStarter
{
    public function __construct(
        private readonly KeystoneClient $client,
        private readonly AcpLauncher $launcher,
        private readonly AgentEventMapper $eventMapper,
        private readonly AskPromptBuilder $promptBuilder,
        private readonly Clock $clock,
    ) {}

    public function start(CompanionConfigData $config, CompanionJobData $job): ?ActiveAgentAsk
    {
        $messageId = $job->payload['ai_message_id'] ?? null;

        if (! is_numeric($messageId) || (int) $messageId <= 0) {
            $this->failJobBestEffort($config, $job->id, 'Missing ai_message_id in job payload.');

            return null;
        }

        try {
            $ask = $this->client->getAsk($config->server, $config->token, (int) $messageId);
        } catch (JobNotFoundException|ServerRequestException $exception) {
            $this->failJobBestEffort($config, $job->id, $exception->getMessage());

            return null;
        }

        if ($ask->status !== 'pending') {
            return null;
        }

        $repoPath = $this->launcher->resolveLinkedRepo($config, $ask->projectId);
        if ($repoPath === null) {
            return $this->failPreLaunch(
                $config,
                $job->id,
                $ask->id,
                "Project #{$ask->projectId} is not linked to a valid git repository on this computer.",
            );
        }

        $binaryPath = $this->launcher->findAllowlistedBinary(AgentKind::Antigravity);
        if ($binaryPath === null) {
            return $this->failPreLaunch($config, $job->id, $ask->id, 'Antigravity CLI binary was not found on PATH.');
        }

        try {
            $started = $this->launcher->startAndInitialize($binaryPath, $repoPath);
        } catch (Throwable $exception) {
            return $this->failPreLaunch($config, $job->id, $ask->id, $exception->getMessage());
        }

        return new ActiveAgentAsk(
            messageId: $ask->id,
            jobId: $job->id,
            projectId: $ask->projectId,
            repoPath: $repoPath,
            prompt: $this->promptBuilder->build($ask),
            acp: $started['acp'],
            eventMapper: $this->eventMapper,
            client: $this->client,
            clock: $this->clock,
            initialRequestId: $started['initialRequestId'],
        );
    }

    private function failPreLaunch(CompanionConfigData $config, int $jobId, int $messageId, string $reason): null
    {
        try {
            $this->client->finishAsk($config->server, $config->token, $messageId, [
                'status' => 'failed',
                'failure_reason' => $reason,
            ]);
        } catch (ServerRequestException) {
            $this->failJobBestEffort($config, $jobId, $reason);
        }

        return null;
    }

    private function failJobBestEffort(CompanionConfigData $config, int $jobId, string $reason): void
    {
        try {
            $this->client->failJob($config->server, $config->token, $jobId, $reason);
        } catch (ServerRequestException) {
            // Best-effort companion job sync.
        }
    }
}
