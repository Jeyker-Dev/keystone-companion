<?php

namespace App\Services;

use InvalidArgumentException;

final class SetupCommandValidator
{
    /**
     * Validate a per-project worktree setup command argument list.
     *
     * @return list<string>
     */
    public static function validate(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('Setup command must be a non-empty list of strings.');
        }

        if ($value === []) {
            throw new InvalidArgumentException('Setup command list must not be empty.');
        }

        $validated = [];

        foreach ($value as $index => $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException("Setup command item at index {$index} must be a string.");
            }

            if (str_contains($item, "\0")) {
                throw new InvalidArgumentException("Setup command item at index {$index} must not contain null bytes.");
            }

            $validated[] = $item;
        }

        $program = $validated[0];

        if (trim($program) === '') {
            throw new InvalidArgumentException('Setup command program name must not be empty.');
        }

        if (str_contains($program, '/') || str_contains($program, '\\')) {
            throw new InvalidArgumentException('Setup command program name must not contain path separators.');
        }

        if (preg_match('/\s/', $program) === 1) {
            throw new InvalidArgumentException('Setup command program name must not contain whitespace.');
        }

        return $validated;
    }
}
