<?php

namespace App\Services\Assistant;

use Carbon\CarbonImmutable;

final class ToolPolicy
{
    public const NAMES = ['read_saved_monitoring', 'read_declared_agronomy', 'read_report_metadata'];

    public const MAX_ROWS = 10;

    public const MAX_CALLS = 4;

    public const MAX_ROUNDS = 2;

    public const MAX_SECONDS = 45;

    public const MAX_RESULT_BYTES = 8000;

    public const MAX_TOTAL_RESULT_BYTES = 16000;

    public static function definitions(ToolConsent $consent): array
    {
        $descriptions = [
            'read_saved_monitoring' => 'Lê somente estados de verificações meteorológicas já salvos para a gleba autorizada. O período filtra a criação da verificação. Não consulta previsão nova, medições ou risco atual.',
            'read_declared_agronomy' => 'Lê mudanças de cultura com início no período e produtividade obtida declarada no período, da operação da gleba autorizada. Não é previsão de rendimento nem produtividade medida da gleba.',
            'read_report_metadata' => 'Lê somente metadados de relatórios climáticos salvos cujos períodos estejam inteiramente no intervalo solicitado. Não lê documentos, séries, arquivos nem conteúdo do relatório.',
        ];

        return array_map(fn (string $name): array => [
            'type' => 'function',
            'function' => [
                'name' => $name, 'description' => $descriptions[$name], 'strict' => true,
                'parameters' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'plot_ref' => ['type' => 'string', 'enum' => ['selected_plot']],
                        'from' => ['type' => 'string', 'format' => 'date', 'description' => 'Data inicial, dentro do consentimento informado.'],
                        'to' => ['type' => 'string', 'format' => 'date', 'description' => 'Data final inclusiva, dentro do consentimento informado.'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_ROWS],
                    ],
                    'required' => ['plot_ref', 'from', 'to', 'limit'],
                ],
            ],
        ], $consent->tools);
    }

    public static function validPeriod(string $from, string $to): bool
    {
        foreach ([$from, $to] as $value) {
            if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return false;
            }
        }

        return $from >= '2000-01-01' && $from <= $to && $to <= now('UTC')->toDateString()
            && CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC')) <= 365;
    }
}
