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
        return $this->agentDetector->findFirstExecutable($agentKind->acpBinaryNames());
    }

    /**
     * Spawn an ACP process and send the initial `initialize` JSON-RPC request.
     *
     * @param  list<string>  $arguments
     * @return array{acp: AcpClient, initialRequestId: int}
     */
    public function startAndInitialize(
        string $binaryPath,
        string $workingDirectory,
        array $arguments = ['acp', '--disable-telemetry'],
    ): array {
        $acp = new AcpClient;
        $initRequestId = $this->reinitialize($acp, $binaryPath, $workingDirectory, $arguments);

        return [
            'acp' => $acp,
            'initialRequestId' => $initRequestId,
        ];
    }

    /**
     * Start or restart an ACP process on an existing client and send `initialize`.
     *
     * @param  list<string>  $arguments
     */
    public function reinitialize(
        AcpClient $acp,
        string $binaryPath,
        string $workingDirectory,
        array $arguments = ['acp', '--disable-telemetry'],
    ): int {
        try {
            $acp->start($binaryPath, $arguments, $workingDirectory);

            return $acp->sendRequest('initialize', [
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
    }
}
