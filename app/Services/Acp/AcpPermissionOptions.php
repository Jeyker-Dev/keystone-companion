<?php

namespace App\Services\Acp;

class AcpPermissionOptions
{
    /**
     * Extract normalized permission options from an ACP `session/request_permission` payload.
     *
     * @param  array<string, mixed>  $params
     * @return list<array{optionId: string, name: string, kind: string}>
     */
    public static function parse(array $params): array
    {
        $options = [];

        foreach (is_array($params['options'] ?? null) ? $params['options'] : [] as $option) {
            if (! is_array($option) || ! isset($option['optionId'], $option['name'], $option['kind'])) {
                continue;
            }

            $options[] = [
                'optionId' => (string) $option['optionId'],
                'name' => (string) $option['name'],
                'kind' => (string) $option['kind'],
            ];
        }

        return $options;
    }

    /**
     * Select a reject option from ACP permission options, falling back to cancelled.
     *
     * @param  list<array{optionId: string, name: string, kind: string}>  $options
     * @return array<string, mixed>
     */
    public static function rejectOutcome(array $options): array
    {
        foreach ($options as $option) {
            if ($option['kind'] === 'reject_once') {
                return [
                    'outcome' => [
                        'outcome' => 'selected',
                        'optionId' => $option['optionId'],
                    ],
                ];
            }
        }

        foreach ($options as $option) {
            if (str_starts_with($option['kind'], 'reject')) {
                return [
                    'outcome' => [
                        'outcome' => 'selected',
                        'optionId' => $option['optionId'],
                    ],
                ];
            }
        }

        return [
            'outcome' => ['outcome' => 'cancelled'],
        ];
    }
}
