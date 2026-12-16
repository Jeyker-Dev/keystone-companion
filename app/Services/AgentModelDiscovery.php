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

    /** @var list<AgentKind> */
    private const array PROBE_KINDS = [AgentKind::Antigravity, AgentKind::ClaudeCode, AgentKind::OpenCode, AgentKind::Codex];

    /** @var array<string, CarbonImmutable> */
    private array $lastAttemptAtByKind = [];

    /**
     * @var array<string, array{
     *     models: list<array{id: string, name: string}>|null,
     *     currentModelId: string|null,
     *     efforts: list<array{id: string, name: string}>|null,
     *     currentEffortId: string|null,
     * }>
     */
    private array $learnedByCli = [];

    private ?AcpClient $probeAcp = null;

    private ?string $probeTempDir = null;

    private ?int $pendingRequestId = null;

    private string $probePhase = 'idle';

    private ?CarbonImmutable $probeStartedAt = null;

    private ?AgentKind $probeKind = null;

    public function __construct(
        private readonly AcpLauncher $launcher,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  list<DetectedAgentData>  $detectedAgents
     */
    public function maybeStartProbe(array $detectedAgents): void
    {
        if ($this->probeAcp !== null) {
            return;
        }

        $now = $this->clock->now();

        foreach (self::PROBE_KINDS as $kind) {
            if (! $this->isDetected($kind->toAgentCli(), $detectedAgents)) {
                continue;
            }

            $lastAttemptAt = $this->lastAttemptAtByKind[$kind->value] ?? null;

            if ($lastAttemptAt !== null && $lastAttemptAt->addSeconds(self::REFRESH_INTERVAL_SECONDS)->gt($now)) {
                continue;
            }

            $this->lastAttemptAtByKind[$kind->value] = $now;

            if ($this->startProbeFor($kind, $now)) {
                return;
            }
        }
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

            if ($this->probePhase === 'creating_session' && $this->probeKind !== null) {
                $this->extractFromSessionResult($this->probeKind, $result);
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
        $this->probeKind = null;
    }

    /**
     * @param  list<DetectedAgentData>  $agents
     * @return list<DetectedAgentData>
     */
    public function enrichDetectedAgents(array $agents): array
    {
        return array_map(function (DetectedAgentData $agent): DetectedAgentData {
            $learned = $this->learnedByCli[$agent->cli->value] ?? null;

            if ($learned === null) {
                return $agent;
            }

            $enriched = $agent;

            if ($learned['models'] !== null) {
                $enriched = $enriched->withModels($learned['models'], $learned['currentModelId']);
            }

            if ($learned['efforts'] !== null) {
                $enriched = $enriched->withEfforts($learned['efforts'], $learned['currentEffortId']);
            }

            return $enriched;
        }, $agents);
    }

    /**
     * @param  list<DetectedAgentData>  $detectedAgents
     */
    private function isDetected(AgentCli $cli, array $detectedAgents): bool
    {
        foreach ($detectedAgents as $agent) {
            if ($agent->cli === $cli) {
                return true;
            }
        }

        return false;
    }

    private function startProbeFor(AgentKind $kind, CarbonImmutable $now): bool
    {
        $binaryPath = $this->launcher->findAllowlistedBinary($kind);

        if ($binaryPath === null) {
            return false;
        }

        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'keystone-model-probe-'.bin2hex(random_bytes(6));

        if (! @mkdir($tempDir, 0700, true) && ! is_dir($tempDir)) {
            return false;
        }

        try {
            $started = $this->launcher->startAndInitialize($binaryPath, $tempDir, $kind->acpArguments());
        } catch (Throwable) {
            @rmdir($tempDir);

            return false;
        }

        $this->probeAcp = $started['acp'];
        $this->probeTempDir = $tempDir;
        $this->pendingRequestId = $started['initialRequestId'];
        $this->probePhase = 'initializing';
        $this->probeStartedAt = $now;
        $this->probeKind = $kind;

        return true;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function extractFromSessionResult(AgentKind $kind, array $result): void
    {
        $legacy = $this->parseLegacyModels($result['models'] ?? null);
        $options = $this->parseConfigOptions($result['configOptions'] ?? null, $kind->effortConfigId());

        $models = $options['models'] ?? $legacy['models'];
        $currentModelId = $options['models'] !== null ? $options['currentModelId'] : $legacy['currentModelId'];

        if ($models === null && $options['efforts'] === null) {
            return;
        }

        $this->learnedByCli[$kind->toAgentCli()->value] = [
            'models' => $models,
            'currentModelId' => $currentModelId,
            'efforts' => $options['efforts'],
            'currentEffortId' => $options['currentEffortId'],
        ];
    }

    /**
     * @return array{models: list<array{id: string, name: string}>|null, currentModelId: string|null}
     */
    private function parseLegacyModels(mixed $modelsBlock): array
    {
        $empty = ['models' => null, 'currentModelId' => null];

        if (! is_array($modelsBlock) || ! is_array($modelsBlock['availableModels'] ?? null)) {
            return $empty;
        }

        $choices = [];

        foreach ($modelsBlock['availableModels'] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $choices[] = ['value' => $entry['modelId'] ?? $entry['id'] ?? null, 'name' => $entry['name'] ?? null];
        }

        $models = $this->normalizeChoices($choices);

        if ($models === null) {
            return $empty;
        }

        return ['models' => $models, 'currentModelId' => $this->validCurrent($modelsBlock['currentModelId'] ?? null, $models)];
    }

    /**
     * @return array{models: list<array{id: string, name: string}>|null, currentModelId: string|null, efforts: list<array{id: string, name: string}>|null, currentEffortId: string|null}
     */
    private function parseConfigOptions(mixed $configOptions, string $effortConfigId): array
    {
        $parsed = ['models' => null, 'currentModelId' => null, 'efforts' => null, 'currentEffortId' => null];

        if (! is_array($configOptions)) {
            return $parsed;
        }

        foreach ($configOptions as $option) {
            if (! is_array($option) || ! is_array($option['options'] ?? null)) {
                continue;
            }

            $choices = array_map(
                static fn (mixed $choice): array => is_array($choice)
                    ? ['value' => $choice['value'] ?? null, 'name' => $choice['name'] ?? null]
                    : ['value' => null, 'name' => null],
                $option['options'],
            );
            $normalized = $this->normalizeChoices($choices);

            if ($normalized === null) {
                continue;
            }

            if (($option['id'] ?? null) === 'model') {
                $parsed['models'] = $normalized;
                $parsed['currentModelId'] = $this->validCurrent($option['currentValue'] ?? null, $normalized);
            }

            if (($option['id'] ?? null) === $effortConfigId) {
                $parsed['efforts'] = $normalized;
                $parsed['currentEffortId'] = $this->validCurrent($option['currentValue'] ?? null, $normalized);
            }
        }

        return $parsed;
    }

    /**
     * @param  list<array{value: mixed, name: mixed}>  $choices
     * @return list<array{id: string, name: string}>|null
     */
    private function normalizeChoices(array $choices): ?array
    {
        $parsed = [];
        $seenIds = [];

        foreach ($choices as $choice) {
            $id = is_string($choice['value']) ? trim($choice['value']) : '';
            $name = is_string($choice['name']) ? trim($choice['name']) : '';

            if ($id === '' || $name === '' || isset($seenIds[$id])) {
                continue;
            }

            $seenIds[$id] = true;
            $parsed[] = ['id' => $id, 'name' => $name];

            if (count($parsed) >= self::MAX_MODELS) {
                break;
            }
        }

        return $parsed === [] ? null : $parsed;
    }

    /**
     * @param  list<array{id: string, name: string}>  $choices
     */
    private function validCurrent(mixed $current, array $choices): ?string
    {
        if (! is_string($current)) {
            return null;
        }

        $trimmed = trim($current);

        foreach ($choices as $choice) {
            if ($choice['id'] === $trimmed) {
                return $trimmed;
            }
        }

        return null;
    }
}
