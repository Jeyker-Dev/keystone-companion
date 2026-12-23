<?php

namespace App\Exceptions;

final class UpdateFailedException extends CompanionException
{
    public static function releaseCheck(string $reason): self
    {
        return new self("Could not check for new releases: {$reason}.");
    }

    public static function download(string $artifact, string $version): self
    {
        return new self("Could not download {$artifact} for v{$version}. Nothing was replaced.");
    }

    public static function malformedChecksum(string $version): self
    {
        return new self("The checksum file for v{$version} is malformed. Nothing was replaced.");
    }

    public static function replace(string $reason): self
    {
        return new self("Could not replace the installed binary: {$reason}. Nothing was replaced.");
    }
}
