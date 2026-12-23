<?php

namespace App\Enums;

enum AgentKind: string
{
    case Antigravity = 'antigravity';
    case ClaudeCode = 'claude-code';
    case OpenCode = 'opencode';
    case Codex = 'codex';

    public function toAgentCli(): AgentCli
    {
        return match ($this) {
            self::Antigravity => AgentCli::Antigravity,
            self::ClaudeCode => AgentCli::ClaudeCode,
            self::OpenCode => AgentCli::OpenCode,
            self::Codex => AgentCli::Codex,
        };
    }

    /**
     * Executables that speak ACP for this agent, checked in order.
     *
     * @return list<string>
     */
    public function supportsEffort(): bool
    {
        return match ($this) {
            self::Antigravity, self::OpenCode => false,
            self::ClaudeCode, self::Codex => true,
        };
    }

    /**
     * @return array{method: string, params: array<string, string>}
     */
    public function selectionRequest(string $sessionId, string $selection, string $value): array
    {
        if ($this === self::Antigravity) {
            return ['method' => 'session/set_model', 'params' => ['sessionId' => $sessionId, 'modelId' => $value]];
        }

        return [
            'method' => 'session/set_config_option',
            'params' => ['sessionId' => $sessionId, 'configId' => $selection, 'value' => $value],
        ];
    }

    public function acpBinaryNames(): array
    {
        return match ($this) {
            self::Antigravity, self::OpenCode => $this->toAgentCli()->candidateBinaries(),
            self::ClaudeCode => ['claude-agent-acp'],
            self::Codex => ['codex-acp'],
        };
    }

    /**
     * @return list<string>
     */
    public function acpArguments(): array
    {
        return match ($this) {
            self::Antigravity => ['acp', '--disable-telemetry'],
            self::ClaudeCode => [],
            self::OpenCode => ['acp'],
            self::Codex => [],
        };
    }

    public function missingBinaryMessage(): string
    {
        return match ($this) {
            self::Antigravity => 'Antigravity CLI binary was not found on PATH.',
            self::ClaudeCode => 'Claude Code ACP adapter (claude-agent-acp) was not found on PATH.',
            self::OpenCode => 'OpenCode CLI binary was not found on PATH.',
            self::Codex => 'Codex ACP adapter (codex-acp) was not found on PATH.',
        };
    }

    /**
     * Session mode the companion sets before an Ask prompt. Antigravity and OpenCode answer in plan mode; Claude Code runs in default so write permissions reach the relay.
     */
    public function requiredModeId(): string
    {
        return match ($this) {
            self::Antigravity, self::OpenCode => 'plan',
            self::ClaudeCode => 'default',
            self::Codex => 'read-only',
        };
    }

    /**
     * Model the companion selects when the user did not pick one. Codex's adapter defaults to a model a ChatGPT account may not access.
     */
    public function defaultModelId(): ?string
    {
        return match ($this) {
            self::Codex => 'codex-auto-review',
            default => null,
        };
    }

    /**
     * Session mode the companion sets when starting an agent run.
     */
    public function runStartModeId(): string
    {
        return match ($this) {
            self::Antigravity => 'accept-edits',
            self::ClaudeCode => 'acceptEdits',
            self::OpenCode => 'plan',
            self::Codex => 'auto',
        };
    }

    /**
     * Config option id that carries the reasoning effort for this agent.
     */
    public function effortConfigId(): string
    {
        return match ($this) {
            self::Codex => 'reasoning_effort',
            self::ClaudeCode, self::Antigravity, self::OpenCode => 'effort',
        };
    }
}
