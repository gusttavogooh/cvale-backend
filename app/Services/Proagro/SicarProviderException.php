<?php

namespace App\Services\Proagro;

use RuntimeException;

class SicarProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfterSeconds = 5)
    {
        parent::__construct($message);
    }
}
