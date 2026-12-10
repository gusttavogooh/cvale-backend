<?php

namespace App\Services\InspectionSigning;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Inspections\FieldInspectionInput;
use App\Services\Inspections\FieldInspectionPdf;
use App\Services\Inspections\FieldInspections;

class InspectionSigningSource
{
    public function __construct(private FieldInspections $inspections, private FieldInspectionPdf $pdf) {}

    public function resolve(User $user, string $inspectionId, string $documentId, ?array $expected = null): array
    {
        try {
            return $this->verified($user, $inspectionId, $documentId, $expected);
        } catch (IntegrationException $error) {
            throw new IntegrationException(
                'Não foi possível verificar o documento privado. Consulte a vistoria e seu fluxo real de PDF; não substitua o arquivo nem presuma emissão ou assinatura. '.$error->getMessage(),
                $error->status, $error->retryAfterSeconds,
            );
        }
    }

    private function verified(User $user, string $inspectionId, string $documentId, ?array $expected): array
    {
        $inspection = $this->inspections->record($user, $inspectionId, true);
        abort_if($inspection->document_id === null, 409,
            'A vistoria ainda não possui PDF privado. Use “Gerar PDF privado” no registro real antes de preparar a solicitação; nenhum documento será gerado por este fluxo.');
        abort_unless($inspection->document_id === $documentId, 404, 'PDF não encontrado para esta vistoria, conta e workspace.');
        $this->inspections->assertCurrent($user, $inspection);
        $document = $this->inspections->document($inspection);
        abort_if($document === null, 409, 'O vínculo do PDF privado está indisponível. Consulte a vistoria e o fluxo real de geração do PDF.');
        $response = $this->pdf->download($user, $inspectionId);
        abort_unless(is_string($response->getContent()) && hash_equals($inspection->pdf_hash, hash('sha256', $response->getContent())), 409,
            'O PDF mudou durante a verificação. Consulte a vistoria; não foi preparada nem enviada uma assinatura.');
        $source = [
            'inspectionId' => $inspection->id,
            'documentId' => $document->id,
            'documentSha256' => $inspection->pdf_hash,
            'inspectionPayloadHash' => $inspection->payload_hash,
            'contextVersion' => $inspection->context_version,
            'geometryHash' => $inspection->geometry_hash,
            'schemaVersion' => FieldInspectionInput::VERSION,
            'documentType' => FieldInspectionInput::TYPE,
            'contentVerified' => true,
            'visibility' => 'private',
            'downloadRequiresSession' => true,
        ];
        if ($expected !== null) {
            foreach (['documentSha256', 'inspectionPayloadHash', 'contextVersion'] as $key) {
                abort_unless(hash_equals($source[$key], $expected[$key]), 409,
                    'O PDF, o registro ou o contexto não corresponde à seleção atual. Consulte a vistoria e use somente o documento real; se o contexto mudou, registre outra vistoria.');
            }
        }

        return $source;
    }
}
