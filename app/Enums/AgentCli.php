<?php

namespace App\Enums;

enum AgentCli: string
{
    case ClaudeCode = 'claude-code';
    case Codex = 'codex';
    case GeminiCli = 'gemini-cli';
    case Antigravity = 'antigravity';
    case OpenCode = 'opencode';

    public function label(): string
    {
        return match ($this) {
            self::ClaudeCode => 'Claude Code',
            self::Codex => 'Codex',
            self::GeminiCli => 'Gemini CLI',
            self::Antigravity => 'Antigravity',
            self::OpenCode => 'OpenCode',
        };
    }

    /**
     * Arguments of the CLI's own read-only sign-in status command, or null when the CLI has none.
     *
     * @return list<string>|null
     */
    public function authStatusArguments(): ?array
    {
        return match ($this) {
            self::ClaudeCode => ['auth', 'status'],
            self::Codex => ['login', 'status'],
            self::GeminiCli, self::Antigravity, self::OpenCode => null,
        };
    }

    /**
     * Allowlisted executable names checked for this agent CLI.
     *
     * @return list<string>
     */
    public function candidateBinaries(): array
    {
        return match ($this) {
            self::ClaudeCode => ['claude'],
            self::Codex => ['codex'],
            self::GeminiCli => ['gemini'],
            self::Antigravity => ['agy', 'antigravity'],
            self::OpenCode => ['opencode'],
        };
    }
}
