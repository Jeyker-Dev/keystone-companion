<?php

use App\Services\Acp\AgentEventMapper;

it('maps an ACP plan update to a plan event with its entries', function (): void {
    $entries = [
        ['content' => 'Read the brief', 'priority' => 'high', 'status' => 'in_progress'],
        ['content' => 'Write tests', 'priority' => 'medium', 'status' => 'pending'],
    ];

    $mapped = (new AgentEventMapper)->mapSessionUpdate([
        'sessionId' => 'session-1',
        'update' => [
            'sessionUpdate' => 'plan',
            'entries' => $entries,
        ],
    ]);

    expect($mapped)->toBe([
        'type' => 'plan',
        'payload' => ['entries' => $entries],
    ]);
});

it('still maps usage updates after adding plan events (regression)', function (): void {
    $mapped = (new AgentEventMapper)->mapSessionUpdate([
        'sessionId' => 'session-1',
        'update' => [
            'sessionUpdate' => 'usage_update',
            'used' => 1200,
            'size' => 200000,
        ],
    ]);

    expect($mapped)->toBe([
        'type' => 'usage',
        'payload' => ['used' => 1200, 'size' => 200000],
    ]);
});
