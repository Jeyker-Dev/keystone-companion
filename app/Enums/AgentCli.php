<?php

namespace App\Enums;

enum AgentCli: string
{
    case ClaudeCode = 'claude-code';
    case Codex = 'codex';
    case GeminiCli = 'gemini-cli';
    case Antigravity = 'antigravity';

    public function label(): string
    {
        return match ($this) {
            self::ClaudeCode => 'Claude Code',
            self::Codex => 'Codex',
            self::GeminiCli => 'Gemini CLI',
            self::Antigravity => 'Antigravity',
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
            self::Antigravity => ['antigravity', 'agy'],
        };
    }
}
