<?php

use App\Enums\AgentCli;
use App\Enums\AgentKind;
use App\Services\Acp\AcpLauncher;
use App\Services\AgentDetector;
use App\Services\GitRepository;

beforeEach(function (): void {
    $this->fakeBinDir = createTempTestDir('keystone-companion-acp-bins');
});

afterEach(function (): void {
    removeTempTestDir($this->fakeBinDir ?? null);
});

it('keeps the Antigravity ACP launch profile unchanged', function (): void {
    expect(AgentKind::Antigravity->acpArguments())->toBe(['acp', '--disable-telemetry'])
        ->and(AgentKind::Antigravity->requiredModeId())->toBe('plan')
        ->and(AgentKind::Antigravity->acpBinaryNames())->toBe(['agy', 'antigravity']);
});

it('defines the Claude Code ACP launch profile through the claude-agent-acp adapter', function (): void {
    expect(AgentKind::ClaudeCode->toAgentCli())->toBe(AgentCli::ClaudeCode)
        ->and(AgentKind::ClaudeCode->acpBinaryNames())->toBe(['claude-agent-acp'])
        ->and(AgentKind::ClaudeCode->acpArguments())->toBe([])
        ->and(AgentKind::ClaudeCode->requiredModeId())->toBe('default');
});

it('finds the ACP adapter binary for the requested agent kind only', function (): void {
    file_put_contents($this->fakeBinDir.'/claude-agent-acp', "#!/bin/sh\nexit 0\n");
    chmod($this->fakeBinDir.'/claude-agent-acp', 0755);

    $launcher = new AcpLauncher(new AgentDetector($this->fakeBinDir), new GitRepository);

    expect($launcher->findAllowlistedBinary(AgentKind::ClaudeCode))
        ->toBe($this->fakeBinDir.'/claude-agent-acp')
        ->and($launcher->findAllowlistedBinary(AgentKind::Antigravity))->toBeNull();
});
