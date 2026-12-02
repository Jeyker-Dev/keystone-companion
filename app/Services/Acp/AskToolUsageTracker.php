<?php

namespace App\Services\Acp;

class AskToolUsageTracker
{
    public const int MAX_MCP_CALLS = 50;

    public const int MAX_COMMANDS = 50;

    public const int MAX_TOOL_NAME_LENGTH = 120;

    public const int MAX_COMMAND_TEXT_LENGTH = 500;

    /** @var list<array{server: string, tool: string, outcome: string}> */
    private array $mcpCalls = [];

    /** @var list<array{text: string, outcome: string}> */
    private array $commands = [];

    /** @var array<string, array<string, mixed>> */
    private array $metadataByCallId = [];

    /** @var array<string, array{bucket: string, index: int}> */
    private array $entryMapByKey = [];

    /**
     * @param  array<string, mixed>  $params
     */
    public function recordSessionUpdate(array $params): void
    {
        $update = $params['update'] ?? null;

        if (! is_array($update)) {
            return;
        }

        $sessionUpdate = $update['sessionUpdate'] ?? null;

        if ($sessionUpdate !== 'tool_call' && $sessionUpdate !== 'tool_call_update') {
            return;
        }

        $callId = $this->extractCallId($update);
        $merged = $this->mergeMetadata($callId, $update);
        $classified = $this->classifyToolCall($merged);

        if ($classified === null) {
            return;
        }

        $status = strtolower(trim((string) ($merged['status'] ?? '')));

        $outcome = match ($status) {
            'completed', 'success', 'succeeded' => 'allowed',
            'failed', 'error' => 'failed',
            'rejected' => 'denied',
            default => null,
        };

        if ($outcome === null) {
            return;
        }

        $key = $callId !== null ? 'call:'.$callId : 'update:'.count($this->mcpCalls).':'.count($this->commands);
        $this->upsert($key, $classified, $outcome, preserveDenied: true);
    }

    /**
     * @param  array<string, mixed>  $toolCall
     */
    public function recordPermissionOutcome(string $acpRequestId, array $toolCall, string $outcome): void
    {
        if (! in_array($outcome, ['allowed', 'denied', 'failed'], true)) {
            return;
        }

        $callId = $this->extractCallId($toolCall);
        $merged = $this->mergeMetadata($callId, $toolCall);
        $classified = $this->classifyToolCall($merged);

        if ($classified === null) {
            return;
        }

        $key = $callId !== null ? 'call:'.$callId : 'perm:'.$acpRequestId;
        $this->upsert($key, $classified, $outcome, preserveDenied: false);
    }

    /**
     * @param  list<string>  $filesRead
     * @return array<string, mixed>
     */
    public function buildToolsUsedPayload(array $filesRead): array
    {
        $toolsUsed = [];

        if ($filesRead !== []) {
            $toolsUsed['files_read'] = $filesRead;
        }

        if ($this->mcpCalls !== []) {
            $toolsUsed['mcp_calls'] = $this->mcpCalls;
        }

        if ($this->commands !== []) {
            $toolsUsed['commands'] = $this->commands;
        }

        return $toolsUsed;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractCallId(array $payload): ?string
    {
        $raw = $payload['toolCallId'] ?? null;

        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }

        $trimmed = trim((string) $raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeMetadata(?string $callId, array $incoming): array
    {
        if ($callId === null) {
            return $incoming;
        }

        $existing = $this->metadataByCallId[$callId] ?? [];
        $merged = array_merge($existing, array_filter($incoming, static fn (mixed $v): bool => $v !== null && $v !== ''));
        $this->metadataByCallId[$callId] = $merged;

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $toolCall
     * @return array{type: 'mcp', server: string, tool: string}|array{type: 'command', text: string}|null
     */
    private function classifyToolCall(array $toolCall): ?array
    {
        $kind = strtolower(trim((string) ($toolCall['kind'] ?? '')));
        $title = trim((string) ($toolCall['title'] ?? ''));
        $rawInput = is_array($toolCall['rawInput'] ?? null)
            ? $toolCall['rawInput']
            : (is_array($toolCall['args'] ?? null) ? $toolCall['args'] : []);

        $isMcp = $kind === 'mcp'
            || preg_match('/^mcp(?:\s+tool\b|\s*[·:\/|]|\s*$)/iu', $title) === 1
            || (is_string($rawInput['server'] ?? null) && is_string($rawInput['tool'] ?? null));

        if ($isMcp) {
            return $this->parseMcpCall($toolCall, $rawInput, $title);
        }

        if ($kind !== 'execute') {
            return null;
        }

        $rawCommand = $rawInput['command']
            ?? $rawInput['CommandLine']
            ?? $rawInput['cmd']
            ?? ($title !== '' ? $title : null);

        if (! is_string($rawCommand)) {
            return null;
        }

        $text = $this->normalizeSingleLine($rawCommand, self::MAX_COMMAND_TEXT_LENGTH);

        if ($text === null) {
            return null;
        }

        return [
            'type' => 'command',
            'text' => $text,
        ];
    }

    /**
     * @param  array<string, mixed>  $toolCall
     * @param  array<string, mixed>  $rawInput
     * @return array{type: 'mcp', server: string, tool: string}
     */
    private function parseMcpCall(array $toolCall, array $rawInput, string $title): array
    {
        $explicitServer = $toolCall['server'] ?? $rawInput['server'] ?? $rawInput['serverName'] ?? $rawInput['mcpServer'] ?? null;
        $explicitTool = $toolCall['tool'] ?? $rawInput['tool'] ?? $rawInput['toolName'] ?? null;

        if (is_string($explicitServer) && is_string($explicitTool)) {
            $server = $this->normalizeSingleLine($explicitServer, self::MAX_TOOL_NAME_LENGTH);
            $tool = $this->normalizeSingleLine($explicitTool, self::MAX_TOOL_NAME_LENGTH);

            if ($server !== null && $tool !== null) {
                return ['type' => 'mcp', 'server' => $server, 'tool' => $tool];
            }
        }

        if (preg_match('/^mcp\s*[·:|]\s*([^·:|]+?)\s*[·:|]\s*(.+)$/iu', $title, $matches) === 1) {
            $server = $this->normalizeSingleLine($matches[1], self::MAX_TOOL_NAME_LENGTH) ?? 'mcp';
            $tool = $this->normalizeSingleLine($matches[2], self::MAX_TOOL_NAME_LENGTH) ?? 'unknown';

            return ['type' => 'mcp', 'server' => $server, 'tool' => $tool];
        }

        $rest = trim((string) preg_replace('/^mcp(?:\s+tool)?\s*[:·|-]?\s*/iu', '', $title));

        if (str_starts_with($rest, 'mcp__')) {
            $rest = substr($rest, 5);
        }

        $server = 'mcp';
        $tool = $rest !== '' ? $rest : ($title !== '' ? $title : 'unknown');

        if (preg_match('/^([a-zA-Z0-9_-]+)(?:\/|:|\.|__)([a-zA-Z0-9_.:-]+)$/', $rest, $matches) === 1) {
            $server = $matches[1];
            $tool = $matches[2];
        }

        return [
            'type' => 'mcp',
            'server' => $this->normalizeSingleLine($server, self::MAX_TOOL_NAME_LENGTH) ?? 'mcp',
            'tool' => $this->normalizeSingleLine($tool, self::MAX_TOOL_NAME_LENGTH) ?? 'unknown',
        ];
    }

    /**
     * @param  array{type: 'mcp', server: string, tool: string}|array{type: 'command', text: string}  $classified
     */
    private function upsert(string $key, array $classified, string $outcome, bool $preserveDenied): void
    {
        if (isset($this->entryMapByKey[$key])) {
            $existing = $this->entryMapByKey[$key];

            if ($existing['bucket'] === 'mcp') {
                if ($preserveDenied && $this->mcpCalls[$existing['index']]['outcome'] === 'denied') {
                    return;
                }

                $this->mcpCalls[$existing['index']]['outcome'] = $outcome;

                return;
            }

            if ($preserveDenied && $this->commands[$existing['index']]['outcome'] === 'denied') {
                return;
            }

            $this->commands[$existing['index']]['outcome'] = $outcome;

            return;
        }

        if ($classified['type'] === 'mcp') {
            if (count($this->mcpCalls) >= self::MAX_MCP_CALLS) {
                return;
            }

            $index = count($this->mcpCalls);
            $this->mcpCalls[] = [
                'server' => $classified['server'],
                'tool' => $classified['tool'],
                'outcome' => $outcome,
            ];
            $this->entryMapByKey[$key] = ['bucket' => 'mcp', 'index' => $index];

            return;
        }

        if (count($this->commands) >= self::MAX_COMMANDS) {
            return;
        }

        $index = count($this->commands);
        $this->commands[] = [
            'text' => $classified['text'],
            'outcome' => $outcome,
        ];
        $this->entryMapByKey[$key] = ['bucket' => 'command', 'index' => $index];
    }

    private function normalizeSingleLine(string $value, int $maxLength): ?string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value));
        $normalized = is_string($cleaned) ? trim($cleaned) : trim($value);

        if ($normalized === '') {
            return null;
        }

        return mb_substr($normalized, 0, $maxLength);
    }
}
