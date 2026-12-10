<?php

namespace App\Services\InspectionSigning;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class InspectionSigningInput
{
    public const VERSION = 'inspection-signing-preparation/1.0';

    public const REQUIREMENTS = [
        'professional_review',
        'technical_inputs',
        'art_assessment',
        'signing_arrangement',
        'signing_materials',
        'recipient_requirements',
    ];

    public const LIMITATIONS = 'Preparação privada e local; nada é enviado ao profissional ou provedor. Não coleta assinatura, certificado ou ART nem verifica identidade profissional. Mesmo uma futura assinatura não transforma automaticamente a vistoria declaratória em laudo oficial, prova de visita, dano ou produtividade, ART ou documento aceito por instituição. Exige avaliação e fluxo reais por profissional habilitado e conferência das exigências do destinatário.';

    public function read(array $input, bool $updating): array
    {
        $allowed = ['requestId', 'contextVersion', 'documentSha256', 'inspectionPayloadHash', 'legalAcknowledged'];
        if ($updating) {
            $allowed = [...$allowed, 'expectedVersion', 'checklist'];
        }
        $this->keys($input, $allowed);
        $rules = [
            'requestId' => ['required', 'uuid'],
            'contextVersion' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/iD'],
            'documentSha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/iD'],
            'inspectionPayloadHash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/iD'],
            'legalAcknowledged' => ['required', 'boolean'],
        ];
        if ($updating) {
            $rules += ['expectedVersion' => ['required', 'integer', 'between:1,1000000000'], 'checklist' => ['required', 'array']];
        }
        $data = Validator::make($input, $rules)->validate();
        if ($data['legalAcknowledged'] !== true) {
            throw ValidationException::withMessages(['legalAcknowledged' => 'Confirme expressamente os limites desta preparação local, sem envio ou assinatura.']);
        }
        foreach (['requestId', 'contextVersion', 'documentSha256', 'inspectionPayloadHash'] as $key) {
            $data[$key] = strtolower($data[$key]);
        }
        if ($updating) {
            $data['expectedVersion'] = (int) $data['expectedVersion'];
            $data['checklist'] = $this->checklist($data['checklist']);
        }

        return $data;
    }

    public function checklist(array $value): array
    {
        $this->keys($value, self::REQUIREMENTS);
        $result = [];
        foreach (self::REQUIREMENTS as $key) {
            if (! in_array($value[$key] ?? null, ['not_started', 'in_progress'], true)) {
                throw ValidationException::withMessages(['checklist.'.$key => 'Informe somente pendente ou em levantamento. Este fluxo não verifica nem conclui insumos, assinatura ou ART.']);
            }
            $result[$key] = $value[$key];
        }

        return $result;
    }

    public function initialChecklist(): array
    {
        return array_fill_keys(self::REQUIREMENTS, 'not_started');
    }

    public function keys(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'Campos não permitidos. Não envie identidade profissional, dados de certificado, assinatura, ART, status oficial ou conclusão técnica neste fluxo local.']);
        }
    }
}
