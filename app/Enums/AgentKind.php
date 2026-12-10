<?php

namespace App\Enums;

enum AgentKind: string
{
    case Antigravity = 'antigravity';
    case ClaudeCode = 'claude-code';

    public function toAgentCli(): AgentCli
    {
        return match ($this) {
            self::Antigravity => AgentCli::Antigravity,
            self::ClaudeCode => AgentCli::ClaudeCode,
        };
    }

    /**
     * Executables that speak ACP for this agent, checked in order.
     *
     * @return list<string>
     */
    public function acpBinaryNames(): array
    {
        return match ($this) {
            self::Antigravity => $this->toAgentCli()->candidateBinaries(),
            self::ClaudeCode => ['claude-agent-acp'],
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
        };
    }

    public function missingBinaryMessage(): string
    {
        return match ($this) {
            self::Antigravity => 'Antigravity CLI binary was not found on PATH.',
            self::ClaudeCode => 'Claude Code ACP adapter (claude-agent-acp) was not found on PATH.',
        };
    }

    /**
     * Session mode the companion sets before a prompt. Antigravity answers in plan mode; Claude Code runs in default so write permissions reach the relay.
     */
    public function requiredModeId(): string
    {
        return match ($this) {
            self::Antigravity => 'plan',
            self::ClaudeCode => 'default',
        };
    }
}
