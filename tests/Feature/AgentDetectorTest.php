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

function createAuthAwareBinary(string $dir, string $name, string $version, string $authOutput, int $authExitCode, string $authArgs, ?string $counterFile = null): void
{
    $counter = $counterFile === null ? '' : 'echo x >> '.escapeshellarg($counterFile)."\n";
    $script = "#!/bin/sh\n"
        .'if [ "$1 $2" = '.escapeshellarg($authArgs)." ]; then\n"
        .$counter
        .'  echo '.escapeshellarg($authOutput)."\n"
        ."  exit {$authExitCode}\n"
        ."fi\n"
        .'echo '.escapeshellarg($version)."\n"
        ."exit 0\n";
    file_put_contents($dir.'/'.$name, $script);
    chmod($dir.'/'.$name, 0755);
}

it('reports Codex as signed in when codex login status says so', function (): void {
    createAuthAwareBinary($this->fakeBinDir, 'codex', 'codex-cli 0.177.4', 'Logged in using ChatGPT', 0, 'login status');

    $payload = array_map(static fn ($agent): array => $agent->toPayload(), (new AgentDetector($this->fakeBinDir))->detect());

    expect($payload)->toBe([
        ['name' => AgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'signed_in'],
    ]);
});

it('reports Codex as signed out when codex login status says not logged in', function (): void {
    createAuthAwareBinary($this->fakeBinDir, 'codex', 'codex-cli 0.177.4', 'Not logged in', 1, 'login status');

    $payload = array_map(static fn ($agent): array => $agent->toPayload(), (new AgentDetector($this->fakeBinDir))->detect());

    expect($payload)->toBe([
        ['name' => AgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'signed_out'],
    ]);
});

it('reports Claude Code from the loggedIn field of claude auth status', function (bool $loggedIn, string $expected): void {
    createAuthAwareBinary(
        $this->fakeBinDir,
        'claude',
        '2.1.341 (Claude Code)',
        json_encode(['loggedIn' => $loggedIn, 'authMethod' => 'claude.ai'], JSON_THROW_ON_ERROR),
        0,
        'auth status',
    );

    $payload = array_map(static fn ($agent): array => $agent->toPayload(), (new AgentDetector($this->fakeBinDir))->detect());

    expect($payload[0]['auth_status'])->toBe($expected);
})->with([
    'signed in' => [true, 'signed_in'],
    'signed out' => [false, 'signed_out'],
]);

it('omits auth_status when the CLI has no status command or its output is not recognised', function (): void {
    createFakeBinary($this->fakeBinDir, 'agy', 'antigravity-cli v2.0.1');
    createAuthAwareBinary($this->fakeBinDir, 'codex', 'codex-cli 0.9.4', 'unexpected output', 0, 'login status');

    $payload = array_map(static fn ($agent): array => $agent->toPayload(), (new AgentDetector($this->fakeBinDir))->detect());

    expect($payload)->toBe([
        ['name' => AgentCli::Codex->value, 'version' => '0.9.4'],
        ['name' => AgentCli::Antigravity->value, 'version' => '2.0.1', 'capabilities' => ['ask']],
    ]);
});

it('checks auth status at most once per CLI within the cache window', function (): void {
    $counterFile = $this->fakeBinDir.'/auth-calls.txt';
    createAuthAwareBinary($this->fakeBinDir, 'codex', 'codex-cli 0.177.4', 'Logged in using ChatGPT', 0, 'login status', $counterFile);

    $detector = new AgentDetector($this->fakeBinDir);
    $detector->detect();
    $detector->detect();

    expect(file_exists($counterFile) ? count(file($counterFile)) : 0)->toBe(1);
});
