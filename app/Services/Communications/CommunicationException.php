<?php

namespace App\Services\Communications;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class CommunicationException extends RuntimeException implements ShouldntReport
{
    public function __construct(string $message, public readonly int $status = 400, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
