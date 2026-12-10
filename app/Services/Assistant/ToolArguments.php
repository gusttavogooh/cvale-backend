<?php

namespace App\Services\Assistant;

use App\Exceptions\IntegrationException;
use JsonException;
use stdClass;

final readonly class ToolArguments
{
    private function __construct(public string $from, public string $to, public int $limit) {}

    public static function fromJson(string $json, ToolConsent $consent): self
    {
        try {
            $input = strlen($json) <= 1024 ? json_decode($json, false, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $input = null;
        }
        $fields = $input instanceof stdClass ? get_object_vars($input) : [];
        // All four values are scalars; counting member keys also rejects duplicate JSON members.
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"\\s*:/', $json, $members);
        if (count($fields) !== 4 || count($members[0]) !== 4
            || array_diff(array_keys($fields), ['plot_ref', 'from', 'to', 'limit']) !== []
            || ($fields['plot_ref'] ?? null) !== 'selected_plot'
            || ! is_string($fields['from'] ?? null) || ! is_string($fields['to'] ?? null)
            || ! ToolPolicy::validPeriod($fields['from'], $fields['to'])
            || $fields['from'] < $consent->from || $fields['to'] > $consent->to
            || ! is_int($fields['limit'] ?? null) || $fields['limit'] < 1 || $fields['limit'] > ToolPolicy::MAX_ROWS) {
            throw new IntegrationException('A IA solicitou uma consulta com argumentos inválidos ou fora do consentimento. Nada foi salvo.', 502);
        }

        return new self($fields['from'], $fields['to'], $fields['limit']);
    }

    public function toArray(): array
    {
        return ['plot_ref' => 'selected_plot', 'from' => $this->from, 'to' => $this->to, 'limit' => $this->limit];
    }
}
