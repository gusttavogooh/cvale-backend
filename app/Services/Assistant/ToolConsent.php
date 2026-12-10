<?php

namespace App\Services\Assistant;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ToolConsent
{
    private function __construct(
        public string $plotId,
        public string $from,
        public string $to,
        public array $tools,
    ) {}

    public static function fromInput(mixed $input): ?self
    {
        if ($input === null) {
            return null;
        }
        $keys = ['consent', 'plotId', 'from', 'to', 'tools'];
        if (! is_array($input) || array_is_list($input)
            || count($input) !== count($keys) || array_diff(array_keys($input), $keys) !== []
            || ($input['consent'] ?? null) !== true
            || ! is_string($input['plotId'] ?? null) || ! Str::isUuid($input['plotId'])
            || ! is_string($input['from'] ?? null) || ! is_string($input['to'] ?? null)
            || ! ToolPolicy::validPeriod($input['from'], $input['to'])
            || ! is_array($input['tools'] ?? null) || ! array_is_list($input['tools'])
            || count($input['tools']) < 1 || count($input['tools']) > count(ToolPolicy::NAMES)) {
            self::invalid();
        }
        $tools = [];
        foreach ($input['tools'] as $name) {
            if (! is_string($name) || ! in_array($name, ToolPolicy::NAMES, true) || in_array($name, $tools, true)) {
                self::invalid();
            }
            $tools[] = $name;
        }

        return new self(strtolower($input['plotId']), $input['from'], $input['to'], $tools);
    }

    public function providerScope(): array
    {
        return [
            'plot_ref' => 'selected_plot', 'from' => $this->from, 'to' => $this->to,
            'allowed_tools' => $this->tools, 'max_rows_per_call' => ToolPolicy::MAX_ROWS,
            'scope' => 'Somente a gleba escolhida e, para produtividade declarada, a operação à qual ela pertence. Consentimento apenas para esta mensagem.',
        ];
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages([
            'toolConsent' => 'Autorize explicitamente uma gleba própria, ferramentas da lista e um período de até 366 dias, entre 01/01/2000 e hoje, sem campos adicionais.',
        ]);
    }
}
