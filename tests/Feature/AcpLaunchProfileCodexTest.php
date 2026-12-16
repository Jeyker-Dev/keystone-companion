<?php

use App\Enums\AgentCli;
use App\Enums\AgentKind;
use App\Services\Acp\AcpLauncher;
use App\Services\AgentDetector;
use App\Services\GitRepository;

beforeEach(function (): void {
    $this->fakeBinDir = createTempTestDir('keystone-companion-codex-bins');
});

afterEach(function (): void {
    removeTempTestDir($this->fakeBinDir ?? null);
});

it('defines the Codex ACP launch profile through the codex-acp adapter', function (): void {
    expect(AgentKind::Codex->value)->toBe('codex')
        ->and(AgentKind::Codex->toAgentCli())->toBe(AgentCli::Codex)
        ->and(AgentKind::Codex->acpBinaryNames())->toBe(['codex-acp'])
        ->and(AgentKind::Codex->acpArguments())->toBe([])
        ->and(AgentKind::Codex->missingBinaryMessage())->toBe('Codex ACP adapter (codex-acp) was not found on PATH.');
});

it('starts Codex asks in read-only and runs in workspace-write, never plan', function (): void {
    expect(AgentKind::Codex->requiredModeId())->toBe('read-only')
        ->and(AgentKind::Codex->runStartModeId())->toBe('workspace-write');
});

it('supports Codex reasoning effort through the reasoning_effort config option', function (): void {
    expect(AgentKind::Codex->supportsEffort())->toBeTrue()
        ->and(AgentKind::Codex->effortConfigId())->toBe('reasoning_effort')
        ->and(AgentKind::ClaudeCode->effortConfigId())->toBe('effort');
});

it('sends Codex model and effort choices as session config options', function (): void {
    expect(AgentKind::Codex->selectionRequest('sess-codex-1', 'model', 'gpt-6-luna'))->toBe([
        'method' => 'session/set_config_option',
        'params' => ['sessionId' => 'sess-codex-1', 'configId' => 'model', 'value' => 'gpt-6-luna'],
    ]);
});

it('finds the codex-acp adapter binary for Codex only', function (): void {
    file_put_contents($this->fakeBinDir.'/codex-acp', "#!/bin/sh\nexit 0\n");
    chmod($this->fakeBinDir.'/codex-acp', 0755);

    $launcher = new AcpLauncher(new AgentDetector($this->fakeBinDir), new GitRepository);

    expect($launcher->findAllowlistedBinary(AgentKind::Codex))
        ->toBe($this->fakeBinDir.'/codex-acp')
        ->and($launcher->findAllowlistedBinary(AgentKind::OpenCode))->toBeNull();
});

it('keeps Codex agent config out of run commits', function (): void {
    expect(GitRepository::EXCLUDED_AGENT_PATHS)->toContain('.codex');
});
