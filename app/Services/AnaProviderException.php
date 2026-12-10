<?php

namespace App\Services;

use RuntimeException;

class AnaProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfterSeconds = 30)
    {
        parent::__construct($message);
    }
}
