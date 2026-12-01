<?php

declare(strict_types=1);

$scenario = getenv('FAKE_ACP_SCENARIO') ?: 'success';
$logFile = getenv('FAKE_ACP_LOG') ?: null;
$worktreeFile = getenv('FAKE_ACP_TOUCH_FILE') ?: null;

$log = static function (array $entry) use ($logFile): void {
    if (! is_string($logFile) || $logFile === '') {
        return;
    }

    file_put_contents(
        $logFile,
        json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        FILE_APPEND | LOCK_EX,
    );
};

$send = static function (array $message): void {
    fwrite(STDOUT, json_encode($message, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
};

$log(['event' => 'started', 'argv' => array_slice($argv, 1), 'cwd' => getcwd()]);

if ($scenario === 'crash_on_start') {
    fwrite(STDERR, "fatal: simulated crash on startup\n");
    exit(42);
}

$sessionId = 'sess-fake-1';
$pendingPermissionPromptId = null;

while (($line = fgets(STDIN)) !== false) {
    $trimmed = trim($line);
    if ($trimmed === '') {
        continue;
    }

    $decoded = json_decode($trimmed, true);
    if (! is_array($decoded)) {
        continue;
    }

    $log(['event' => 'received', 'message' => $decoded]);

    // Response to an agent->client request (e.g. session/request_permission).
    if (! isset($decoded['method']) && array_key_exists('id', $decoded)) {
        if ($pendingPermissionPromptId !== null && $decoded['id'] === 'perm-req-1') {
            $outcome = $decoded['result']['outcome']['outcome'] ?? 'unknown';
            $optionId = $decoded['result']['outcome']['optionId'] ?? null;

            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => [
                            'type' => 'text',
                            'text' => "Permission outcome: {$outcome}".($optionId !== null ? " ({$optionId})" : ''),
                        ],
                    ],
                ],
            ]);

            $stopReason = $outcome === 'cancelled' ? 'cancelled' : 'end_turn';
            $send([
                'jsonrpc' => '2.0',
                'id' => $pendingPermissionPromptId,
                'result' => [
                    'stopReason' => $stopReason,
                    'usage' => ['input_tokens' => 50, 'output_tokens' => 25],
                ],
            ]);
            $pendingPermissionPromptId = null;

            if ($outcome === 'cancelled') {
                exit(0);
            }
        }

        continue;
    }

    $method = (string) ($decoded['method'] ?? '');
    $id = $decoded['id'] ?? null;
    $params = is_array($decoded['params'] ?? null) ? $decoded['params'] : [];

    if ($method === 'initialize') {
        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => 1,
                'agentInfo' => ['name' => 'fake-agy', 'version' => '1.5.20'],
            ],
        ]);

        continue;
    }

    if ($method === 'session/new') {
        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'sessionId' => $sessionId,
                'modes' => [
                    'currentModeId' => 'default',
                    'availableModes' => [
                        ['id' => 'default'],
                        ['id' => 'accept-edits'],
                    ],
                ],
            ],
        ]);

        continue;
    }

    if ($method === 'session/set_mode') {
        if ($scenario === 'set_mode_error') {
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32602, 'message' => 'Mode accept-edits is unavailable'],
            ]);
            exit(0);
        }

        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => new stdClass,
        ]);

        continue;
    }

    if ($method === 'session/prompt') {
        if ($scenario === 'crash_during_prompt') {
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_thought_chunk',
                        'content' => ['type' => 'text', 'text' => 'Starting work before crash...'],
                    ],
                ],
            ]);
            fwrite(STDERR, "unexpected crash\n");
            exit(1);
        }

        if ($scenario === 'events_and_oversized') {
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'available_commands_update',
                        'availableCommands' => [['name' => 'help']],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'session_info_update',
                        'title' => 'Refactored billing module',
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_thought_chunk',
                        'content' => ['type' => 'text', 'text' => 'Inspecting files'],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'tool_call',
                        'toolCallId' => 'tc-1',
                        'title' => 'Edit app.php',
                        'kind' => 'edit',
                        'status' => 'in_progress',
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'tool_call_update',
                        'toolCallId' => 'tc-1',
                        'kind' => 'edit',
                        'status' => 'completed',
                        'content' => [['type' => 'diff', 'diff' => "+// small change\n"]],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => ['type' => 'text', 'text' => str_repeat('X', 40000)],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'usage_update',
                        'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
                    ],
                ],
            ]);

            if (is_string($worktreeFile) && $worktreeFile !== '') {
                file_put_contents(getcwd().DIRECTORY_SEPARATOR.$worktreeFile, "changed\n");
            }

            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'stopReason' => 'end_turn',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
                ],
            ]);

            continue;
        }

        if ($scenario === 'permission' || $scenario === 'cancel_during_permission') {
            $pendingPermissionPromptId = $id;
            $send([
                'jsonrpc' => '2.0',
                'id' => 'perm-req-1',
                'method' => 'session/request_permission',
                'params' => [
                    'sessionId' => $sessionId,
                    'toolCall' => [
                        'title' => 'php artisan test --compact',
                        'kind' => 'execute',
                    ],
                    'options' => [
                        ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
                        ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
                    ],
                ],
            ]);

            continue;
        }

        if ($scenario === 'slow_cancel' || $scenario === 'hang_on_cancel') {
            $pendingPermissionPromptId = $id;
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => ['type' => 'text', 'text' => 'Working slowly...'],
                    ],
                ],
            ]);

            continue;
        }

        if ($scenario === 'slow_heartbeat') {
            usleep(200000);
        }

        if (is_string($worktreeFile) && $worktreeFile !== '') {
            $contents = $scenario === 'large_diff'
                ? str_repeat("generated line of code for large diff\n", 9000)
                : "changed by agent\n";
            file_put_contents(getcwd().DIRECTORY_SEPARATOR.$worktreeFile, $contents);
        }

        $send([
            'jsonrpc' => '2.0',
            'method' => 'session/update',
            'params' => [
                'sessionId' => $sessionId,
                'update' => [
                    'sessionUpdate' => 'agent_message_chunk',
                    'content' => ['type' => 'text', 'text' => 'Done!'],
                ],
            ],
        ]);
        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'stopReason' => 'end_turn',
                'usage' => ['input_tokens' => 12, 'output_tokens' => 8],
            ],
        ]);

        continue;
    }

    if ($method === 'session/cancel') {
        if ($scenario === 'slow_cancel' && $pendingPermissionPromptId !== null) {
            $send([
                'jsonrpc' => '2.0',
                'id' => $pendingPermissionPromptId,
                'result' => [
                    'stopReason' => 'cancelled',
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ],
            ]);
            $pendingPermissionPromptId = null;
            exit(0);
        }

        if ($scenario === 'hang_on_cancel') {
            // Intentionally ignore session/cancel to exercise the 10s grace timeout.
            continue;
        }
    }
}
