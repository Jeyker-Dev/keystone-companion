<?php

namespace App\Services;

use App\Contracts\Clock;
use App\Data\DetectedAgentData;
use App\Enums\AgentCli;
use App\Enums\AgentKind;
use App\Services\Acp\AcpClient;
use App\Services\Acp\AcpLauncher;
use Carbon\CarbonImmutable;
use Throwable;

class AgentModelDiscovery
{
    public const int REFRESH_INTERVAL_SECONDS = 3600;

    public const int PROBE_TIMEOUT_SECONDS = 15;

    public const int MAX_MODELS = 50;

    private ?CarbonImmutable $lastAttemptAt = null;

    /** @var list<array{id: string, name: string}>|null */
    private ?array $cachedModels = null;

    private ?string $cachedCurrentModelId = null;

    private ?AcpClient $probeAcp = null;

    private ?string $probeTempDir = null;

    private ?int $pendingRequestId = null;

    private string $probePhase = 'idle';

    private ?CarbonImmutable $probeStartedAt = null;

    public function __construct(
        private readonly AcpLauncher $launcher,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  list<DetectedAgentData>  $detectedAgents
     */
    public function maybeStartProbe(array $detectedAgents): void
    {
        $hasAntigravity = false;

        foreach ($detectedAgents as $agent) {
            if ($agent->cli === AgentCli::Antigravity) {
                $hasAntigravity = true;
                break;
            }
        }

        if (! $hasAntigravity || $this->probeAcp !== null) {
            return;
        }

        $now = $this->clock->now();

        if ($this->lastAttemptAt !== null && $this->lastAttemptAt->addSeconds(self::REFRESH_INTERVAL_SECONDS)->gt($now)) {
            return;
        }

        $this->lastAttemptAt = $now;
        $binaryPath = $this->launcher->findAllowlistedBinary(AgentKind::Antigravity);

        if ($binaryPath === null) {
            return;
        }

        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keystone-model-probe-'.bin2hex(random_bytes(6));

        if (! @mkdir($tempDir, 0700, true) && ! is_dir($tempDir)) {
            return;
        }

        try {
            $started = $this->launcher->startAndInitialize($binaryPath, $tempDir);
        } catch (Throwable) {
            @rmdir($tempDir);

            return;
        }

        $this->probeAcp = $started['acp'];
        $this->probeTempDir = $tempDir;
        $this->pendingRequestId = $started['initialRequestId'];
        $this->probePhase = 'initializing';
        $this->probeStartedAt = $now;
    }

    public function isProbing(): bool
    {
        return $this->probeAcp !== null;
    }

    public function pump(): void
    {
        if ($this->probeAcp === null) {
            return;
        }

        $now = $this->clock->now();

        if ($this->probeStartedAt !== null && $this->probeStartedAt->addSeconds(self::PROBE_TIMEOUT_SECONDS)->lte($now)) {
            $this->stopProbe();

            return;
        }

        $pump = $this->probeAcp->pump();

        foreach ($pump->responses as $response) {
            if (($response['id'] ?? null) !== $this->pendingRequestId) {
                continue;
            }

            if (is_array($response['error'] ?? null)) {
                $this->stopProbe();

                return;
            }

            $result = is_array($response['result'] ?? null) ? $response['result'] : [];

            if ($this->probePhase === 'initializing') {
                $this->probePhase = 'creating_session';

                try {
                    $this->pendingRequestId = $this->probeAcp->sendRequest('session/new', [
                        'cwd' => $this->probeTempDir,
                        'mcpServers' => [],
                    ]);
                } catch (Throwable) {
                    $this->stopProbe();
                }

                return;
            }

            if ($this->probePhase === 'creating_session') {
                $this->extractModelsFromSessionResult($result);
                $this->stopProbe();

                return;
            }
        }

        if (! $pump->running) {
            $this->stopProbe();
        }
    }

    public function stopProbe(): void
    {
        $this->probeAcp?->stop();

        if ($this->probeTempDir !== null && is_dir($this->probeTempDir)) {
            @rmdir($this->probeTempDir);
        }

        $this->probeAcp = null;
        $this->probeTempDir = null;
        $this->pendingRequestId = null;
        $this->probePhase = 'idle';
        $this->probeStartedAt = null;
    }

    /**
     * @param  list<DetectedAgentData>  $agents
     * @return list<DetectedAgentData>
     */
    public function enrichDetectedAgents(array $agents): array
    {
        if ($this->cachedModels === null) {
            return $agents;
        }

        return array_map(
            fn (DetectedAgentData $agent): DetectedAgentData => $agent->cli === AgentCli::Antigravity
                ? $agent->withModels($this->cachedModels, $this->cachedCurrentModelId)
                : $agent,
            $agents,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function extractModelsFromSessionResult(array $result): void
    {
        $modelsBlock = $result['models'] ?? null;

        if (! is_array($modelsBlock)) {
            return;
        }

        $rawAvailable = $modelsBlock['availableModels'] ?? null;

        if (! is_array($rawAvailable)) {
            return;
        }

        $parsed = [];
        $seenIds = [];

        foreach ($rawAvailable as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $rawId = $entry['modelId'] ?? $entry['id'] ?? null;
            $rawName = $entry['name'] ?? null;

            if (! is_string($rawId) || ! is_string($rawName)) {
                continue;
            }

            $id = trim($rawId);
            $name = trim($rawName);

            if ($id === '' || $name === '' || isset($seenIds[$id])) {
                continue;
            }

            $seenIds[$id] = true;
            $parsed[] = ['id' => $id, 'name' => $name];

            if (count($parsed) >= self::MAX_MODELS) {
                break;
            }
        }

        if ($parsed === []) {
            return;
        }

        $rawCurrent = $modelsBlock['currentModelId'] ?? null;
        $currentId = is_string($rawCurrent) && trim($rawCurrent) !== '' ? trim($rawCurrent) : null;

        $this->cachedModels = $parsed;
        $this->cachedCurrentModelId = ($currentId !== null && isset($seenIds[$currentId])) ? $currentId : null;
    }
}
