<?php

namespace App\Enums;

enum AgentKind: string
{
    case Antigravity = 'antigravity';

    public function toAgentCli(): AgentCli
    {
        return match ($this) {
            self::Antigravity => AgentCli::Antigravity,
        };
    }
}
