<?php

namespace App\Services\Assistant;

final readonly class AuthorizedToolScope
{
    public function __construct(public ToolConsent $consent, public string $operationId, public string $geometryHash) {}
}
