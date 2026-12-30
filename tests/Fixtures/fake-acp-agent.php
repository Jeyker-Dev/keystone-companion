<?php

declare(strict_types=1);

$scenario = getenv('FAKE_ACP_SCENARIO') ?: 'success';
$logFile = getenv('FAKE_ACP_LOG') ?: null;
$worktreeFile = getenv('FAKE_ACP_TOUCH_FILE') ?: null;
$rawModels = getenv('FAKE_ACP_MODELS') ?: null;
$setModelError = getenv('FAKE_ACP_SET_MODEL_ERROR') === '1';
$setModeErrorMode = getenv('FAKE_ACP_SET_MODE_ERROR_MODE') ?: null;
$crashOnPrompt = is_numeric(getenv('FAKE_ACP_CRASH_ON_PROMPT')) ? (int) getenv('FAKE_ACP_CRASH_ON_PROMPT') : null;
$crashOnceFile = getenv('FAKE_ACP_CRASH_ONCE_FILE') ?: null;
$exitAfterPrompt = is_numeric(getenv('FAKE_ACP_EXIT_AFTER_PROMPT')) ? (int) getenv('FAKE_ACP_EXIT_AFTER_PROMPT') : null;
$hangOnProbe = getenv('FAKE_ACP_HANG_ON_PROBE') === '1';
$crashOnProbe = getenv('FAKE_ACP_CRASH_ON_PROBE') === '1';
$finishFile = getenv('FAKE_ACP_FINISH_FILE') ?: null;
$streamDir = getenv('FAKE_ACP_STREAM_DIR') ?: null;
$exitFile = getenv('FAKE_ACP_EXIT_FILE') ?: null;
$loadSessionSupported = getenv('FAKE_ACP_LOAD_SESSION') === '1';
$replayOnLoad = getenv('FAKE_ACP_REPLAY_ON_LOAD') === '1';
$isProbeProcess = str_contains((string) getcwd(), 'keystone-model-probe-');

$log = static function (array $entry) use ($logFile): void {
    if (! is_string($logFile) || $logFile === '') {
        return;
    }

    $entry['pid'] = getmypid();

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

if ($scenario === 'crash_on_start' || ($crashOnProbe && $isProbeProcess)) {
    fwrite(STDERR, "fatal: simulated crash on startup\n");
    exit(42);
}

$sessionId = 'sess-fake-1';
$pendingPermissionPromptId = null;
$pendingFinishMessages = null;
$activeStreamPromptId = null;
$promptCount = 0;

$readLine = static function () use ($finishFile, $streamDir, $exitFile, &$pendingFinishMessages, &$pendingPermissionPromptId, &$activeStreamPromptId, $send): string|false {
    $hasFinishFile = is_string($finishFile) && $finishFile !== '';
    $hasStreamDir = is_string($streamDir) && $streamDir !== '';
    $hasExitFile = is_string($exitFile) && $exitFile !== '';

    if (! $hasFinishFile && ! $hasStreamDir && ! $hasExitFile) {
        return fgets(STDIN);
    }

    while (true) {
        if ($hasExitFile && is_file($exitFile)) {
            @unlink($exitFile);
            exit(0);
        }

        if ($hasFinishFile && $pendingFinishMessages !== null && is_file($finishFile)) {
            foreach ($pendingFinishMessages as $message) {
                $send($message);
            }
            $pendingFinishMessages = null;
            $pendingPermissionPromptId = null;
        }

        if ($hasStreamDir && $activeStreamPromptId !== null && is_dir($streamDir)) {
            $files = glob($streamDir.'/*.json');

            if (is_array($files) && $files !== []) {
                sort($files, SORT_STRING);

                foreach ($files as $file) {
                    $raw = file_get_contents($file);

                    if (! is_string($raw) || $raw === '') {
                        @unlink($file);

                        continue;
                    }

                    $item = json_decode($raw, true);

                    if (! is_array($item)) {
                        @unlink($file);

                        continue;
                    }

                    if (($item['finish'] ?? false) === true) {
                        $send([
                            'jsonrpc' => '2.0',
                            'id' => $activeStreamPromptId,
                            'result' => [
                                'stopReason' => 'end_turn',
                                'usage' => ['input_tokens' => 25, 'output_tokens' => 15],
                            ],
                        ]);
                        $activeStreamPromptId = null;
                    } else {
                        $send($item);
                    }

                    @unlink($file);
                }
            }
        }

        $read = [STDIN];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 10_000);

        if ($ready === false) {
            return false;
        }

        if ($ready > 0) {
            return fgets(STDIN);
        }
    }
};

while (($line = $readLine()) !== false) {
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
        $respId = $decoded['id'];

        if ($pendingPermissionPromptId !== null && $scenario === 'ask_tools_used' && is_string($respId) && str_starts_with($respId, 'tu-perm-')) {
            if ($respId === 'tu-perm-1') {
                $send([
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => $sessionId,
                        'update' => [
                            'sessionUpdate' => 'tool_call_update',
                            'toolCallId' => 'cmd-1',
                            'kind' => 'execute',
                            'status' => 'completed',
                        ],
                    ],
                ]);
                $send([
                    'jsonrpc' => '2.0',
                    'id' => 'tu-perm-2',
                    'method' => 'session/request_permission',
                    'params' => [
                        'sessionId' => $sessionId,
                        'toolCall' => [
                            'toolCallId' => 'cmd-2',
                            'title' => 'Run failing test',
                            'kind' => 'execute',
                            'rawInput' => ['command' => 'vendor/bin/pest --fail'],
                        ],
                        'options' => [
                            ['optionId' => 'allow-cmd', 'name' => 'Allow once', 'kind' => 'allow_once'],
                            ['optionId' => 'reject-plan', 'name' => 'Reject', 'kind' => 'reject_once'],
                        ],
                    ],
                ]);
            } elseif ($respId === 'tu-perm-2') {
                $send([
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => $sessionId,
                        'update' => [
                            'sessionUpdate' => 'tool_call_update',
                            'toolCallId' => 'cmd-2',
                            'kind' => 'execute',
                            'status' => 'failed',
                        ],
                    ],
                ]);
                $send([
                    'jsonrpc' => '2.0',
                    'id' => 'tu-perm-3',
                    'method' => 'session/request_permission',
                    'params' => [
                        'sessionId' => $sessionId,
                        'toolCall' => [
                            'toolCallId' => 'cmd-3',
                            'title' => 'rm -rf tmp',
                            'kind' => 'execute',
                        ],
                        'options' => [
                            ['optionId' => 'allow-cmd', 'name' => 'Allow once', 'kind' => 'allow_once'],
                            ['optionId' => 'reject-plan', 'name' => 'Reject', 'kind' => 'reject_once'],
                        ],
                    ],
                ]);
            } elseif ($respId === 'tu-perm-3') {
                $send([
                    'jsonrpc' => '2.0',
                    'id' => 'tu-perm-4',
                    'method' => 'session/request_permission',
                    'params' => [
                        'sessionId' => $sessionId,
                        'toolCall' => [
                            'toolCallId' => 'mcp-1',
                            'title' => 'MCP Tool engram/mem_search',
                            'kind' => 'execute',
                        ],
                        'options' => [
                            ['optionId' => 'allow-cmd', 'name' => 'Allow once', 'kind' => 'allow_once'],
                            ['optionId' => 'reject-plan', 'name' => 'Reject', 'kind' => 'reject_once'],
                        ],
                    ],
                ]);
            } elseif ($respId === 'tu-perm-4') {
                $send([
                    'jsonrpc' => '2.0',
                    'id' => 'tu-perm-5',
                    'method' => 'session/request_permission',
                    'params' => [
                        'sessionId' => $sessionId,
                        'toolCall' => [
                            'toolCallId' => 'mcp-2',
                            'title' => 'MCP · keystone · add_task',
                            'kind' => 'execute',
                        ],
                        'options' => [
                            ['optionId' => 'allow-cmd', 'name' => 'Allow once', 'kind' => 'allow_once'],
                            ['optionId' => 'reject-plan', 'name' => 'Reject', 'kind' => 'reject_once'],
                        ],
                    ],
                ]);
            } elseif ($respId === 'tu-perm-5') {
                $send([
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => $sessionId,
                        'update' => [
                            'sessionUpdate' => 'agent_message_chunk',
                            'content' => ['type' => 'text', 'text' => 'Tools executed.'],
                        ],
                    ],
                ]);
                $send([
                    'jsonrpc' => '2.0',
                    'id' => $pendingPermissionPromptId,
                    'result' => [
                        'stopReason' => 'end_turn',
                        'usage' => ['input_tokens' => 90, 'output_tokens' => 15],
                    ],
                ]);
                $pendingPermissionPromptId = null;
            }

            continue;
        }

        if ($pendingPermissionPromptId !== null && ($respId === 'perm-req-1' || $respId === 'ask-perm-1')) {
            $outcome = $decoded['result']['outcome']['outcome'] ?? 'unknown';
            $optionId = $decoded['result']['outcome']['optionId'] ?? null;

            $chunkMessage = [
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
            ];

            $stopReason = $outcome === 'cancelled' ? 'cancelled' : 'end_turn';
            $resultMessage = [
                'jsonrpc' => '2.0',
                'id' => $pendingPermissionPromptId,
                'result' => [
                    'stopReason' => $stopReason,
                    'usage' => ['input_tokens' => 50, 'output_tokens' => 25],
                ],
            ];

            if (is_string($finishFile) && $finishFile !== '' && $outcome !== 'cancelled') {
                $pendingFinishMessages = [$chunkMessage, $resultMessage];
            } else {
                $send($chunkMessage);
                $send($resultMessage);
                $pendingPermissionPromptId = null;

                if ($outcome === 'cancelled') {
                    exit(0);
                }
            }
        }

        continue;
    }

    $method = (string) ($decoded['method'] ?? '');
    $id = $decoded['id'] ?? null;
    $params = is_array($decoded['params'] ?? null) ? $decoded['params'] : [];

    if ($method === 'initialize') {
        $initResult = [
            'protocolVersion' => 1,
            'agentInfo' => ['name' => 'fake-agy', 'version' => '1.5.20'],
        ];

        if ($loadSessionSupported) {
            $initResult['agentCapabilities'] = ['loadSession' => true];
        }

        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $initResult,
        ]);

        continue;
    }

    if ($method === 'session/load') {
        if ($scenario === 'load_session_error') {
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32602, 'message' => 'Session not found'],
            ]);

            continue;
        }

        if ($replayOnLoad) {
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $params['sessionId'] ?? $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => ['type' => 'text', 'text' => 'Replayed history message'],
                    ],
                ],
            ]);
        }

        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => new stdClass,
        ]);

        continue;
    }

    if ($method === 'session/new') {
        if ($hangOnProbe && $isProbeProcess) {
            continue;
        }

        $newResult = [
            'sessionId' => $sessionId,
            'modes' => [
                'currentModeId' => 'default',
                'availableModes' => [
                    ['id' => 'default'],
                    ['id' => 'accept-edits'],
                    ['id' => 'plan'],
                ],
            ],
        ];

        if (is_string($rawModels) && $rawModels !== '') {
            $decodedModels = json_decode($rawModels, true);
            if (is_array($decodedModels)) {
                $newResult['models'] = $decodedModels;
            }
        }

        $rawConfigOptions = getenv('FAKE_ACP_CONFIG_OPTIONS');
        if (is_string($rawConfigOptions) && $rawConfigOptions !== '') {
            $decodedConfigOptions = json_decode($rawConfigOptions, true);
            if (is_array($decodedConfigOptions)) {
                $newResult['configOptions'] = $decodedConfigOptions;
            }
        }

        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $newResult,
        ]);

        continue;
    }

    if ($method === 'session/set_mode') {
        $requestedModeId = is_string($params['modeId'] ?? null) ? $params['modeId'] : 'unknown';

        if ($scenario === 'set_mode_error') {
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32602, 'message' => "Mode {$requestedModeId} is unavailable"],
            ]);
            exit(0);
        }

        if ($setModeErrorMode !== null && $requestedModeId === $setModeErrorMode) {
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32602, 'message' => "Mode {$requestedModeId} is unavailable"],
            ]);

            continue;
        }

        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => new stdClass,
        ]);
        $log(['event' => 'set_mode_responded', 'modeId' => $requestedModeId]);

        continue;
    }

    if ($method === 'session/set_model') {
        $requestedModelId = is_string($params['modelId'] ?? null) ? $params['modelId'] : 'unknown';

        if ($setModelError || $scenario === 'set_model_error') {
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32602, 'message' => "Unknown model ID: {$requestedModelId}"],
            ]);

            continue;
        }

        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => new stdClass,
        ]);

        continue;
    }

    if ($method === 'session/set_config_option') {
        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => new stdClass,
        ]);

        continue;
    }

    if ($method === 'session/prompt') {
        $promptCount++;

        if (is_string($crashOnceFile) && $crashOnceFile !== '' && ! is_file($crashOnceFile)) {
            file_put_contents($crashOnceFile, "crashed\n");
            fwrite(STDERR, "simulated crash on prompt {$promptCount}\n");
            exit(1);
        }

        if ($crashOnPrompt !== null && $promptCount === $crashOnPrompt) {
            fwrite(STDERR, "simulated crash on prompt {$promptCount}\n");
            exit(1);
        }

        if ($scenario === 'ask_success') {
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_thought_chunk',
                        'content' => ['type' => 'text', 'text' => 'Secret internal thought that must not stream'],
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
                        'toolCallId' => 'read-1',
                        'kind' => 'read',
                        'title' => 'File README.md',
                        'status' => 'in_progress',
                        'locations' => [['path' => getcwd().DIRECTORY_SEPARATOR.'README.md']],
                        'rawInput' => ['Path' => getcwd().DIRECTORY_SEPARATOR.'README.md'],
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
                        'content' => ['type' => 'text', 'text' => 'The README says '],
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
                        'content' => ['type' => 'text', 'text' => 'Demo.'],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'stopReason' => 'end_turn',
                    'usage' => ['input_tokens' => 300, 'output_tokens' => 45],
                ],
            ]);

            if ($exitAfterPrompt !== null && $promptCount === $exitAfterPrompt) {
                exit(0);
            }

            continue;
        }

        if ($scenario === 'ask_empty_then_answer') {
            if ($promptCount === 1) {
                $send([
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => $sessionId,
                        'update' => [
                            'sessionUpdate' => 'agent_thought_chunk',
                            'content' => ['type' => 'text', 'text' => 'Thinking before empty end_turn'],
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
                            'toolCallId' => 'read-empty-1',
                            'kind' => 'read',
                            'title' => 'File README.md',
                            'status' => 'completed',
                            'locations' => [['path' => getcwd().DIRECTORY_SEPARATOR.'README.md']],
                        ],
                    ],
                ]);
                $send([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => [
                        'stopReason' => 'end_turn',
                        'usage' => ['input_tokens' => 100, 'output_tokens' => 5],
                    ],
                ]);

                continue;
            }

            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => ['type' => 'text', 'text' => 'Recovered answer from read files.'],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'stopReason' => 'end_turn',
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 20],
                ],
            ]);

            continue;
        }

        if ($scenario === 'ask_empty_twice') {
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_thought_chunk',
                        'content' => ['type' => 'text', 'text' => "Thought on prompt {$promptCount}"],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'stopReason' => 'end_turn',
                    'usage' => ['input_tokens' => 80, 'output_tokens' => 0],
                ],
            ]);

            continue;
        }

        if ($scenario === 'ask_tools_used') {
            $pendingPermissionPromptId = $id;
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'tool_call',
                        'toolCallId' => 'read-skill-1',
                        'kind' => 'read',
                        'status' => 'completed',
                        'locations' => [['path' => getcwd().DIRECTORY_SEPARATOR.'.agents/skills/clean-code/SKILL.md']],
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
                        'toolCallId' => 'read-readme-1',
                        'kind' => 'read',
                        'status' => 'completed',
                        'locations' => [['path' => getcwd().DIRECTORY_SEPARATOR.'README.md']],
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
                        'toolCallId' => 'mcp-3',
                        'title' => 'MCP Tool mem_context',
                        'kind' => 'mcp',
                        'status' => 'failed',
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
                        'toolCallId' => 'cmd-1',
                        'title' => 'php artisan test --compact',
                        'kind' => 'execute',
                        'status' => 'pending',
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'id' => 'tu-perm-1',
                'method' => 'session/request_permission',
                'params' => [
                    'sessionId' => $sessionId,
                    'toolCall' => [
                        'toolCallId' => 'cmd-1',
                        'title' => 'php artisan test --compact',
                        'kind' => 'execute',
                    ],
                    'options' => [
                        ['optionId' => 'allow-cmd', 'name' => 'Allow once', 'kind' => 'allow_once'],
                        ['optionId' => 'reject-plan', 'name' => 'Reject', 'kind' => 'reject_once'],
                    ],
                ],
            ]);

            continue;
        }

        if ($scenario === 'ask_permission') {
            $pendingPermissionPromptId = $id;
            $permTitle = getenv('FAKE_ACP_PERMISSION_TITLE') ?: 'Run shell command';
            $permKind = getenv('FAKE_ACP_PERMISSION_KIND') ?: 'execute';
            $permCommand = getenv('FAKE_ACP_PERMISSION_COMMAND');
            $send([
                'jsonrpc' => '2.0',
                'id' => 'ask-perm-1',
                'method' => 'session/request_permission',
                'params' => [
                    'sessionId' => $sessionId,
                    'toolCall' => [
                        'title' => $permTitle,
                        'rawInput' => $permCommand === false ? [] : ['command' => $permCommand],
                        'kind' => $permKind,
                    ],
                    'options' => [
                        ['optionId' => 'allow-cmd', 'name' => 'Allow once', 'kind' => 'allow_once'],
                        ['optionId' => 'reject-plan', 'name' => 'Reject', 'kind' => 'reject_always'],
                    ],
                ],
            ]);

            continue;
        }

        if ($scenario === 'ask_many_chunks') {
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_thought_chunk',
                        'content' => ['type' => 'text', 'text' => 'Ignored thought'],
                    ],
                ],
            ]);

            for ($i = 1; $i <= 125; $i++) {
                $send([
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => $sessionId,
                        'update' => [
                            'sessionUpdate' => 'agent_message_chunk',
                            'content' => ['type' => 'text', 'text' => "c{$i}|"],
                        ],
                    ],
                ]);
            }

            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'stopReason' => 'end_turn',
                    'usage' => ['input_tokens' => 50, 'output_tokens' => 125],
                ],
            ]);

            continue;
        }

        if ($scenario === 'ask_oversized_chunks') {
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => ['type' => 'text', 'text' => str_repeat('A', 40000)],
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
                        'content' => ['type' => 'text', 'text' => str_repeat('B', 20000)],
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
                        'content' => ['type' => 'text', 'text' => str_repeat('C', 20000)],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'stopReason' => 'end_turn',
                    'usage' => ['input_tokens' => 80, 'output_tokens' => 80000],
                ],
            ]);

            continue;
        }

        if ($scenario === 'ask_files_read') {
            $rawPaths = getenv('FAKE_ACP_READ_PATHS');
            $paths = is_string($rawPaths) && $rawPaths !== ''
                ? json_decode($rawPaths, true)
                : [];

            foreach (is_array($paths) ? $paths : [] as $idx => $entry) {
                $kind = is_array($entry) ? ($entry['kind'] ?? 'read') : 'read';
                $path = is_array($entry) ? ($entry['path'] ?? '') : (string) $entry;
                $updateType = is_array($entry) ? ($entry['update'] ?? 'tool_call') : 'tool_call';

                $send([
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => $sessionId,
                        'update' => [
                            'sessionUpdate' => $updateType,
                            'toolCallId' => 'tc-read-'.$idx,
                            'kind' => $kind,
                            'status' => 'completed',
                            'locations' => [['path' => $path]],
                            'rawInput' => ['Path' => $path],
                        ],
                    ],
                ]);
            }

            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => ['type' => 'text', 'text' => 'Inspected files.'],
                    ],
                ],
            ]);
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'stopReason' => 'end_turn',
                    'usage' => ['input_tokens' => 40, 'output_tokens' => 10],
                ],
            ]);

            continue;
        }

        if ($scenario === 'ask_hang' || $scenario === 'ask_hang_ignore_cancel') {
            $pendingPermissionPromptId = $id;
            $send([
                'jsonrpc' => '2.0',
                'method' => 'session/update',
                'params' => [
                    'sessionId' => $sessionId,
                    'update' => [
                        'sessionUpdate' => 'agent_message_chunk',
                        'content' => ['type' => 'text', 'text' => 'Thinking...'],
                    ],
                ],
            ]);

            continue;
        }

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

        if ($scenario === 'ask_stream') {
            $activeStreamPromptId = $id;

            if (is_string($streamDir) && $streamDir !== '') {
                file_put_contents($streamDir.'/prompted.flag', '1');
            }

            continue;
        }

        if ($scenario === 'wait_file') {
            $pendingPermissionPromptId = $id;
            $pendingFinishMessages = [
                [
                    'jsonrpc' => '2.0',
                    'method' => 'session/update',
                    'params' => [
                        'sessionId' => $sessionId,
                        'update' => [
                            'sessionUpdate' => 'agent_message_chunk',
                            'content' => ['type' => 'text', 'text' => 'Completed after waiting.'],
                        ],
                    ],
                ],
                [
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => [
                        'stopReason' => 'end_turn',
                        'usage' => ['input_tokens' => 20, 'output_tokens' => 10],
                    ],
                ],
            ];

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

        $chunkMessage = [
            'jsonrpc' => '2.0',
            'method' => 'session/update',
            'params' => [
                'sessionId' => $sessionId,
                'update' => [
                    'sessionUpdate' => 'agent_message_chunk',
                    'content' => ['type' => 'text', 'text' => 'Done!'],
                ],
            ],
        ];
        $stopReasonOverride = getenv('FAKE_ACP_STOP_REASON');
        $resultMessage = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'stopReason' => is_string($stopReasonOverride) && $stopReasonOverride !== '' ? $stopReasonOverride : 'end_turn',
                'usage' => ['input_tokens' => 12, 'output_tokens' => 8],
            ],
        ];

        if ($scenario === 'wait_file_on_second_prompt' && $promptCount === 2 && is_string($finishFile) && $finishFile !== '') {
            $pendingPermissionPromptId = $id;
            $pendingFinishMessages = [$chunkMessage, $resultMessage];

            continue;
        }

        $send($chunkMessage);
        $send($resultMessage);
        $log(['event' => 'prompt_finished', 'prompt_count' => $promptCount]);

        continue;
    }

    if ($method === 'session/cancel') {
        if (($scenario === 'slow_cancel' || $scenario === 'ask_hang') && $pendingPermissionPromptId !== null) {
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

        if ($scenario === 'hang_on_cancel' || $scenario === 'ask_hang_ignore_cancel') {
            // Intentionally ignore session/cancel to exercise the grace timeout.
            continue;
        }
    }
}
