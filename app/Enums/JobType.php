<?php

namespace App\Enums;

enum JobType: string
{
    case Ping = 'ping';
    case AgentRun = 'agent_run';
    case AskAgent = 'ask_agent';
    case RunBriefDraft = 'run_brief_draft';
}
