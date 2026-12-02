<?php

namespace App\Services\Acp;

use App\Data\CompanionConfigData;
use App\Enums\AgentKind;
use App\Services\AgentDetector;
use App\Services\GitRepository;
use RuntimeException;
use Throwable;

class AcpLauncher
{
    public const int ACP_PROTOCOL_VERSION = 1;

    public function __construct(
        private readonly AgentDetector $agentDetector,
        private readonly GitRepository $git,
    ) {}

    public function resolveLinkedRepo(CompanionConfigData $config, int $projectId): ?string
    {
        $repoPath = $config->links[$projectId] ?? null;

        if ($repoPath === null || ! $this->git->isWorkTree($repoPath)) {
            return null;
        }

        return $repoPath;
    }

    public function findAllowlistedBinary(AgentKind $agentKind): ?string
    {
        if ($agentKind !== AgentKind::Antigravity) {
            return null;
        }

        return $this->agentDetector->findBinary($agentKind->toAgentCli());
    }

    /**
     * Spawn an ACP process and send the initial `initialize` JSON-RPC request.
     *
     * @return array{acp: AcpClient, initialRequestId: int}
     */
    public function startAndInitialize(string $binaryPath, string $workingDirectory): array
    {
        $acp = new AcpClient;

        try {
            $acp->start($binaryPath, ['acp', '--disable-telemetry'], $workingDirectory);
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

            throw new RuntimeException("Failed to start ACP process: {$exception->getMessage()}", 0, $exception);
        }

        return [
            'acp' => $acp,
            'initialRequestId' => $initRequestId,
        ];
    }
}
