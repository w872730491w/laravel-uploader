<?php

declare(strict_types=1);

namespace Lanyunit\FileSystem\Uploader\Exceptions;

use RuntimeException;
use Throwable;

class UploaderException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 400,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }
}
