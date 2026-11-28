<?php

namespace App\Services;

class CompanionVersion
{
    public const string FALLBACK_VERSION = '0.1.0';

    public const int MAX_VERSION_LENGTH = 40;

    public static function current(): string
    {
        $configured = config('app.version');

        if (! is_string($configured)) {
            return self::FALLBACK_VERSION;
        }

        $trimmed = ltrim(trim($configured), 'vV');

        if ($trimmed === '' || strtolower($trimmed) === 'unreleased') {
            return self::FALLBACK_VERSION;
        }

        return substr($trimmed, 0, self::MAX_VERSION_LENGTH);
    }
}
