<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Data\CompanionConfigData;
use App\Data\CompanionJobData;
use App\Enums\AgentKind;
use App\Exceptions\ServerRequestException;
use App\Services\Acp\AcpLauncher;
use App\Services\Acp\AcpSessionLifecycle;
use App\Services\Acp\AgentEventMapper;
use Throwable;

class RunBriefDraftStarter
{
    public function __construct(
        private readonly KeystoneClient $client,
        private readonly AcpLauncher $launcher,
        private readonly AgentEventMapper $eventMapper,
        private readonly Clock $clock,
    ) {}

    /**
     * Starts the agent for a run brief draft in an empty scratch folder, with no repository.
     */
    public function start(CompanionConfigData $config, CompanionJobData $job): ?ActiveRunBriefDraft
    {
        $runBriefId = $job->payload['run_brief_id'] ?? null;

        if (! is_numeric($runBriefId) || (int) $runBriefId <= 0) {
            $this->failJobBestEffort($config, $job->id, 'Missing run_brief_id in job payload.');

            return null;
        }

        $runBriefId = (int) $runBriefId;
        $messages = $this->parseMessages($job->payload['messages'] ?? null);

        if ($messages === null) {
            return $this->failPreLaunch($config, $job->id, $runBriefId, 'Missing messages in job payload.');
        }

        $agentKind = AgentKind::tryFrom((string) ($job->payload['agent'] ?? AgentKind::Antigravity->value));

        if ($agentKind === null) {
            return $this->failPreLaunch($config, $job->id, $runBriefId, 'This agent CLI is not supported by the companion.');
        }

        $binaryPath = $this->launcher->findAllowlistedBinary($agentKind);

        if ($binaryPath === null) {
            return $this->failPreLaunch($config, $job->id, $runBriefId, $agentKind->missingBinaryMessage());
        }

        $scratchDirectory = $this->createScratchDirectory();

        if ($scratchDirectory === null) {
            return $this->failPreLaunch($config, $job->id, $runBriefId, 'Could not prepare a working folder for the agent.');
        }

        try {
            $started = $this->launcher->startAndInitialize($binaryPath, $scratchDirectory, $agentKind->acpArguments());
        } catch (Throwable $exception) {
            @rmdir($scratchDirectory);

            return $this->failPreLaunch($config, $job->id, $runBriefId, $exception->getMessage());
        }

        $lifecycle = new AcpSessionLifecycle(
            acp: $started['acp'],
            workingDirectory: $scratchDirectory,
            requiredModeId: $agentKind->requiredModeId(),
            prompt: $this->promptFrom($messages),
            initialRequestId: $started['initialRequestId'],
            requestedModelId: $this->optionalString($job->payload['model_id'] ?? null),
            agentKind: $agentKind,
            requestedEffortId: $this->optionalString($job->payload['effort_id'] ?? null),
        );

        return new ActiveRunBriefDraft(
            runBriefId: $runBriefId,
            acp: $started['acp'],
            eventMapper: $this->eventMapper,
            lifecycle: $lifecycle,
            clock: $this->clock,
            scratchDirectory: $scratchDirectory,
        );
    }

    /**
     * @return list<array{role: string, content: string}>|null
     */
    private function parseMessages(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $messages = [];

        foreach ($raw as $message) {
            if (! is_array($message) || ! is_string($message['role'] ?? null) || ! is_string($message['content'] ?? null)) {
                return null;
            }

            $messages[] = ['role' => $message['role'], 'content' => $message['content']];
        }

        return $messages;
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     */
    private function promptFrom(array $messages): string
    {
        return implode("\n\n", array_map(
            static fn (array $message): string => "[{$message['role']}]\n{$message['content']}",
            $messages,
        ));
    }

    private function createScratchDirectory(): ?string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keystone-brief-draft-'.bin2hex(random_bytes(6));

        if (! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            return null;
        }

        return $directory;
    }

    private function optionalString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private function failPreLaunch(CompanionConfigData $config, int $jobId, int $runBriefId, string $reason): null
    {
        $reason = mb_substr($reason, 0, ActiveRunBriefDraft::MAX_FAILURE_REASON_LENGTH);

        try {
            $this->client->finishRunBriefDraft($config->server, $config->token, $runBriefId, [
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
