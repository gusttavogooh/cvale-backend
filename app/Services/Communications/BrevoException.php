<?php

namespace App\Services\Communications;

class BrevoException extends CommunicationException
{
    public function __construct(
        string $message,
        string $code,
        public readonly bool $attempted = false,
        public readonly bool $uncertain = false,
        int $status = 503,
    ) {
        parent::__construct($message, $status, [
            'code' => $code,
            'deliveryStatus' => $uncertain ? 'unknown' : 'failed',
        ]);
    }
}
