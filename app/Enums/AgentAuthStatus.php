<?php

namespace App\Enums;

enum AgentAuthStatus: string
{
    case SignedIn = 'signed_in';
    case SignedOut = 'signed_out';
}
