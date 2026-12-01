<?php

namespace App\Enums;

enum JobType: string
{
    case Ping = 'ping';
    case AgentRun = 'agent_run';
}
