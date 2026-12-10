<?php

namespace App\Services\CarbonMrv;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CarbonMrvContract
{
    public const VERSION = 'carbon-mrv-preparation/1';

    public const TYPE = 'carbon_mrv_preparation';

    public const LIMITATIONS = 'Dossiê preparatório privado: não gera créditos nem certificação. Não calcula carbono, créditos, preços ou receita. NDVI, CAR, área e declarações não comprovam carbono ou direitos. A regulamentação do SBCE não é API de mercado nem certificadora de gleba. Integridade de bytes não autentica a origem nem comprova a veracidade de documentos.';

    public const CHECKLIST = [
        ['key' => 'methodology', 'status' => 'missing', 'label' => 'Metodologia aplicável ausente', 'pending' => 'Selecionar com profissionais responsáveis uma metodologia aplicável; requisitos e medições ainda não estão definidos.'],
        ['key' => 'contract', 'status' => 'missing', 'label' => 'Contrato e provedor ausentes', 'pending' => 'Definir partes, responsabilidades, consentimentos e condições contratuais fora deste fluxo. Nenhuma contratação foi realizada.'],
        ['key' => 'rights', 'status' => 'missing', 'label' => 'Direitos e autorizações não demonstrados', 'pending' => 'Reunir comprovação dos direitos, das autorizações e da legitimidade das partes. Carteira importada e CAR não substituem essa análise.'],
        ['key' => 'independent_verification', 'status' => 'missing', 'label' => 'Verificação independente ausente', 'pending' => 'Definir avaliação independente e seu escopo após metodologia e contrato. Não há validação ou certificação neste sistema.'],
        ['key' => 'mrv_plan', 'status' => 'undefined', 'label' => 'Plano de monitoramento, relato e verificação indefinido', 'pending' => 'Definir dados, medições, responsáveis, periodicidade e qualidade exigidos pela metodologia que vier a ser escolhida.'],
        ['key' => 'scientific_assessment', 'status' => 'not_assessed', 'label' => 'Elegibilidade e critérios científicos não avaliados', 'pending' => 'Linha de base, adicionalidade, permanência, vazamento e incerteza não foram avaliados. Não há limiares científicos ou conversões automáticas.'],
    ];

    public function input(array $input): array
    {
        if (array_diff(array_keys($input), ['importedPlotId', 'requestId', 'contextVersion', 'notes', 'inspectionIds', 'declarationAccepted']) !== []) {
            throw ValidationException::withMessages(['request' => 'Este fluxo aceita somente preparação declaratória e referências privadas. Créditos, certificados, aprovações, direitos validados e registros externos não são aceitos.']);
        }
        Validator::make($input, [
            'importedPlotId' => ['required', 'uuid'],
            'requestId' => ['required', 'uuid'],
            'contextVersion' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/iD'],
            'notes' => ['present', 'nullable', 'string', 'max:3000'],
            'inspectionIds' => ['present', 'array', 'max:5'],
            'inspectionIds.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'declarationAccepted' => ['required', 'boolean'],
        ])->validate();
        if ($input['declarationAccepted'] !== true || ! array_is_list($input['inspectionIds'])) {
            throw ValidationException::withMessages(['declarationAccepted' => 'Confirme explicitamente a natureza preparatória, privada e não certificada do dossiê.']);
        }
        $notes = $input['notes'] === null ? null : trim(str_replace(["\r\n", "\r"], "\n", $input['notes']));
        if ($notes !== null && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $notes)) {
            throw ValidationException::withMessages(['notes' => 'As anotações contêm caracteres de controle não permitidos.']);
        }
        $ids = array_map(strtolower(...), $input['inspectionIds']);
        sort($ids, SORT_STRING);

        return [
            'importedPlotId' => strtolower($input['importedPlotId']),
            'requestId' => strtolower($input['requestId']),
            'contextVersion' => strtolower($input['contextVersion']),
            'notes' => $notes === '' ? null : $notes,
            'inspectionIds' => $ids,
            'declarationAccepted' => true,
        ];
    }

    public static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
