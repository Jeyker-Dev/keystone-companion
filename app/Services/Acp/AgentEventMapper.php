<?php

namespace App\Services\Acp;

class AgentEventMapper
{
    public const int MAX_EVENT_PAYLOAD_BYTES = 32768;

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

        return [
            'type' => $mappedType,
            'payload' => $this->capPayload($payload),
        ];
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
