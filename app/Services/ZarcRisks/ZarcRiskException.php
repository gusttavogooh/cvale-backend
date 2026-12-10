<?php

namespace App\Services\ZarcRisks;

use RuntimeException;

class ZarcRiskException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
