<?php

namespace App\Services\Inspections;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

class FieldInspectionInput
{
    public const VERSION = 'field-inspection/1.0';

    public const TYPE = 'declaratory_field_inspection';

    public const LIMITATIONS = 'Registro privado de informações declaradas manualmente, sem verificação independente da visita, da identidade profissional ou do conteúdo. Não é laudo oficial, não contém assinatura ou ART e não confirma ocorrência climática, dano, produtividade, aprovação ou enquadramento no Proagro. Informações importadas identificam a operação e a gleba na data do registro; não comprovam a observação em campo.';

    public const TEXT_FIELDS = [
        'visitorName' => [2, 160, true],
        'visitorRole' => [2, 160, true],
        'attendees' => [0, 1000, false],
        'purpose' => [5, 2000, true],
        'methodology' => [5, 4000, true],
        'observedCrop' => [2, 120, true],
        'cropStage' => [0, 160, false],
        'fieldConditions' => [5, 4000, true],
        'observations' => [5, 8000, true],
        'limitations' => [5, 4000, true],
        'recommendations' => [0, 4000, false],
    ];

    public function fields(): array
    {
        return ['visitDate', ...array_keys(self::TEXT_FIELDS), 'declarationAccepted'];
    }

    public function declaration(array $input, ?string $latestDate = null): array
    {
        $latestDate ??= CarbonImmutable::now('America/Sao_Paulo')->toDateString();
        $rules = [
            'visitDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:'.$latestDate],
            'declarationAccepted' => ['required', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== true) {
                    $fail('Confirme expressamente o caráter declaratório e os limites deste registro.');
                }
            }],
        ];
        $declaration = [
            'visitDate' => $input['visitDate'] ?? null,
            'declarationAccepted' => $input['declarationAccepted'] ?? null,
        ];
        foreach (self::TEXT_FIELDS as $field => [$min, $max, $required]) {
            $value = $input[$field] ?? null;
            if (is_string($value)) {
                $value = preg_replace("/\r\n?/", "\n", trim($value));
                if ($value === '' && ! $required) {
                    $value = null;
                }
            }
            $declaration[$field] = $value;
            $rules[$field] = [
                $required ? 'required' : 'nullable', 'string', 'min:'.$min, 'max:'.$max,
                'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',
            ];
        }

        return Validator::make($declaration, $rules)->validate();
    }
}
