<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class IntegrationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 503,
        public readonly int $retryAfterSeconds = 30,
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        $response = response()->json(['message' => $this->getMessage()], $this->status)
            ->header('Cache-Control', 'private, no-store');
        if (in_array($this->status, [429, 503], true)) {
            $response->header('Retry-After', (string) $this->retryAfterSeconds);
        }

        return $response;
    }

    public function report(): void
    {
        Log::warning('Integração indisponível.', ['reason' => $this->getMessage(), 'status' => $this->status]);
    }
}
