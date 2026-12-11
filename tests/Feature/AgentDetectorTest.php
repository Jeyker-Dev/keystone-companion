<?php

use App\Enums\AgentCli;
use App\Services\AgentDetector;

beforeEach(function (): void {
    $this->fakeBinDir = createTempTestDir('keystone-companion-bins');
});

afterEach(function (): void {
    removeTempTestDir($this->fakeBinDir ?? null);
});

function createFakeBinary(string $dir, string $name, string $output, int $exitCode = 0): void
{
    $path = $dir.'/'.$name;
    $script = "#!/bin/sh\necho ".escapeshellarg($output)."\nexit {$exitCode}\n";
    file_put_contents($path, $script);
    chmod($path, 0755);
}

it('detects allowlisted agent CLIs from PATH, parses versions, and skips missing or unknown binaries', function (): void {
    createFakeBinary($this->fakeBinDir, 'claude', '2.1.15 (Claude Code)');
    createFakeBinary($this->fakeBinDir, 'codex', 'codex-cli 0.9.4');
    createFakeBinary($this->fakeBinDir, 'agy', 'antigravity-cli v2.0.1');
    createFakeBinary($this->fakeBinDir, 'cursor', '1.0.0');

    $detector = new AgentDetector($this->fakeBinDir);
    $detected = $detector->detect();

    $payload = array_map(static fn ($agent): array => $agent->toPayload(), $detected);

    expect($payload)->toBe([
        ['name' => AgentCli::ClaudeCode->value, 'version' => '2.1.15'],
        ['name' => AgentCli::Codex->value, 'version' => '0.9.4'],
        ['name' => AgentCli::Antigravity->value, 'version' => '2.0.1', 'capabilities' => ['ask']],
    ]);
});

it('returns an empty list silently when no allowlisted binaries are present', function (): void {
    $detector = new AgentDetector($this->fakeBinDir);

    expect($detector->detect())->toBe([]);
});

it('declares the ask capability only for CLIs whose ACP adapter is installed', function (): void {
    createFakeBinary($this->fakeBinDir, 'claude', '2.1.15 (Claude Code)');

    $payloadFor = fn (): array => array_map(
        static fn ($agent): array => $agent->toPayload(),
        (new AgentDetector($this->fakeBinDir))->detect(),
    );

    expect($payloadFor())->toBe([
        ['name' => AgentCli::ClaudeCode->value, 'version' => '2.1.15'],
    ]);

    createFakeBinary($this->fakeBinDir, 'claude-agent-acp', '0.116.1-preview.3');

    expect($payloadFor())->toBe([
        ['name' => AgentCli::ClaudeCode->value, 'version' => '2.1.15', 'capabilities' => ['ask']],
    ]);
});
