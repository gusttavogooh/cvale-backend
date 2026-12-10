<?php

namespace App\Services\Assistant;

use App\Exceptions\IntegrationException;

final readonly class ToolCall
{
    private function __construct(public string $id, public string $name, public string $arguments) {}

    public static function fromProvider(mixed $input): self
    {
        if (! is_array($input) || count($input) !== 3 || array_diff(array_keys($input), ['id', 'type', 'function']) !== []
            || ($input['type'] ?? null) !== 'function'
            || ! is_string($input['id'] ?? null) || ! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $input['id'])
            || ! is_array($input['function'] ?? null) || count($input['function']) !== 2
            || array_diff(array_keys($input['function']), ['name', 'arguments']) !== []
            || ! is_string($input['function']['name'] ?? null) || ! in_array($input['function']['name'], ToolPolicy::NAMES, true)
            || ! is_string($input['function']['arguments'] ?? null) || strlen($input['function']['arguments']) > 1024) {
            throw new IntegrationException('A IA solicitou uma ferramenta inválida ou não permitida. Nada foi salvo.', 502);
        }

        return new self($input['id'], $input['function']['name'], $input['function']['arguments']);
    }

    public function toArray(ToolArguments $arguments): array
    {
        return [
            'id' => $this->id, 'type' => 'function',
            'function' => ['name' => $this->name, 'arguments' => json_encode($arguments->toArray(), JSON_THROW_ON_ERROR)],
        ];
    }
}
