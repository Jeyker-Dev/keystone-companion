<?php

namespace App\Exceptions;

final class ServiceFileException extends CompanionException
{
    public static function writeFailed(string $path): self
    {
        return new self("Unable to write service file [{$path}].");
    }

    public static function deleteFailed(string $path): self
    {
        return new self("Unable to remove service file [{$path}].");
    }

    public static function directoryCreationFailed(string $directory): self
    {
        return new self("Unable to create service directory [{$directory}].");
    }
}
