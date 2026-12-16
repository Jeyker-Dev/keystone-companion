<?php

namespace App\Services\Acp;

class AgentEventMapper
{
    public const int MAX_EVENT_PAYLOAD_BYTES = 32768;

    public const int MAX_PLAN_ENTRIES = 100;

    public const int MAX_PLAN_ENTRY_CONTENT_BYTES = 200;

    private const int SUMMARY_TRUNCATE_BYTES = 16384;

    private const int STRING_SHRINK_STEP_DIVISOR = 2;

    /**
     * Map an ACP session/update notification payload into a server event shape.
     *
     * @param  array<string, mixed>  $params
     * @return array{type: string, payload: array<string, mixed>}|null
     */
    public function mapSessionUpdate(array $params): ?array
    {
        $update = $params['update'] ?? null;

        if (! is_array($update)) {
            return null;
        }

        $sessionUpdate = $update['sessionUpdate'] ?? null;

        if (! is_string($sessionUpdate)) {
            return null;
        }

        $mappedType = match ($sessionUpdate) {
            'agent_message_chunk' => 'message',
            'agent_thought_chunk' => 'thought',
            'tool_call' => 'tool_call',
            'tool_call_update' => 'tool_call_update',
            'plan' => 'plan',
            'usage_update' => 'usage',
            'session_info_update' => 'session_info',
            default => null,
        };

        if ($mappedType === null) {
            return null;
        }

        $payload = $update;
        unset($payload['sessionUpdate']);

        if (($mappedType === 'message' || $mappedType === 'thought') && ! isset($payload['text'])) {
            $contentText = $payload['content']['text'] ?? null;
            if (is_string($contentText)) {
                $payload['text'] = $contentText;
            }
        }

        if ($mappedType === 'plan') {
            $payload = $this->boundPlanPayload($payload);
        }

        return [
            'type' => $mappedType,
            'payload' => $this->capPayload($payload),
        ];
    }

    /**
     * Extract un-truncated text from an `agent_message_chunk` session/update payload.
     *
     * @param  array<string, mixed>  $params
     */
    public function extractMessageChunkText(array $params): ?string
    {
        $update = $params['update'] ?? null;

        if (! is_array($update) || ($update['sessionUpdate'] ?? null) !== 'agent_message_chunk') {
            return null;
        }

        if (is_string($update['text'] ?? null)) {
            return $update['text'];
        }

        $contentText = $update['content']['text'] ?? null;

        return is_string($contentText) ? $contentText : null;
    }

    /**
     * Extract candidate file paths from a `read` tool_call or tool_call_update notification.
     *
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    public function extractReadToolPaths(array $params): array
    {
        $update = $params['update'] ?? null;

        if (! is_array($update)) {
            return [];
        }

        $sessionUpdate = $update['sessionUpdate'] ?? null;

        if ($sessionUpdate !== 'tool_call' && $sessionUpdate !== 'tool_call_update') {
            return [];
        }

        if (($update['kind'] ?? null) !== 'read') {
            return [];
        }

        $paths = [];

        foreach (is_array($update['locations'] ?? null) ? $update['locations'] : [] as $location) {
            if (is_array($location) && is_string($location['path'] ?? null)) {
                $paths[] = $location['path'];
            }
        }

        foreach (['rawInput', 'args'] as $inputKey) {
            $input = $update[$inputKey] ?? null;

            if (! is_array($input)) {
                continue;
            }

            foreach (['path', 'Path', 'file_path', 'file'] as $field) {
                if (is_string($input[$field] ?? null)) {
                    $paths[] = $input[$field];
                }
            }
        }

        return $paths;
    }

    /**
     * Keep a plan's entries within the event limit so the plan is not reduced to a summary.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function boundPlanPayload(array $payload): array
    {
        if (! is_array($payload['entries'] ?? null)) {
            return $payload;
        }

        $entries = [];
        $truncated = count($payload['entries']) > self::MAX_PLAN_ENTRIES;

        foreach (array_slice($payload['entries'], 0, self::MAX_PLAN_ENTRIES) as $entry) {
            if (is_array($entry) && is_string($entry['content'] ?? null)
                && strlen($entry['content']) > self::MAX_PLAN_ENTRY_CONTENT_BYTES) {
                $entry['content'] = mb_strcut($entry['content'], 0, self::MAX_PLAN_ENTRY_CONTENT_BYTES, 'UTF-8');
                $truncated = true;
            }

            $entries[] = $entry;
        }

        $payload['entries'] = $entries;

        if ($truncated) {
            $payload['truncated'] = true;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function capPayload(array $payload): array
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (strlen($encoded) <= self::MAX_EVENT_PAYLOAD_BYTES) {
            return $payload;
        }

        $maxStringBytes = self::SUMMARY_TRUNCATE_BYTES;
        $candidate = $payload;

        while ($maxStringBytes >= 128) {
            $candidate = $this->shrinkStrings($candidate, $maxStringBytes);
            $candidate['truncated'] = true;

            $reEncoded = json_encode($candidate, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            if (strlen($reEncoded) <= self::MAX_EVENT_PAYLOAD_BYTES) {
                return $candidate;
            }

            $maxStringBytes = intdiv($maxStringBytes, self::STRING_SHRINK_STEP_DIVISOR);
        }

        return [
            'truncated' => true,
            'summary' => mb_strcut($encoded, 0, self::SUMMARY_TRUNCATE_BYTES, 'UTF-8'),
        ];
    }

    /**
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    private function shrinkStrings(array $data, int $maxBytes): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value) && strlen($value) > $maxBytes) {
                $data[$key] = mb_strcut($value, 0, $maxBytes, 'UTF-8');

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->shrinkStrings($value, $maxBytes);
            }
        }

        return $data;
    }
}
