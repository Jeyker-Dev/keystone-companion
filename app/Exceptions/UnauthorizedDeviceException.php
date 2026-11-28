<?php

namespace App\Exceptions;

final class UnauthorizedDeviceException extends CompanionException
{
    public static function make(): self
    {
        return new self('This computer was unpaired or revoked. Run `keystone-companion pair` again.');
    }
}
