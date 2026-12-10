<?php

namespace App\Services\CarbonMrv;

use App\Exceptions\IntegrationException;
use App\Models\CarbonMrvDossier;
use App\Models\CarbonMrvEvidenceRef;
use App\Models\FieldInspection;
use App\Models\User;
use App\Services\Inspections\FieldInspectionPdf;
use App\Services\Inspections\FieldInspections;
use App\Services\Proagro\Geometry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class CarbonMrvDossiers
{
    public function __construct(
        private FieldInspections $inspections,
        private CarbonMrvContract $contract,
        private Geometry $geometry,
        private FieldInspectionPdf $inspectionPdf,
    ) {}

    public function actor(User $user, bool $lock = false): User
    {
        return $this->inspections->actor($user, $lock);
    }

    public function context(User $user, string $plotId): array
    {
        $selection = $this->selection($user, $plotId);
        $rows = FieldInspection::query()->where('user_id', $selection['actor']->getKey())
            ->where('workspace_id', $this->workspace($selection['actor']))
            ->where('operation_id', $selection['context']['operation']['id'])->where('plot_id', $plotId)
            ->where('context_version', $selection['context']['inspectionContextVersion'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get(['id']);
        $candidates = $rows->map(function (FieldInspection $row) use ($user, $selection): array {
            $evidence = $this->evidence($user, $row->id, $selection['context'], true);

            return [
                'id' => $evidence['id'], 'visitDate' => $evidence['visitDate'], 'purpose' => $evidence['purpose'],
                'payloadHash' => $evidence['payloadHash'], 'hasPrivatePdf' => $evidence['pdf'] !== null,
                'nature' => 'manual_declaration', 'authenticity' => 'not_asserted',
            ];
        })->all();
        $this->assertSelection($user, $selection['context']);

        return $this->envelope($this->actor($user)) + [
            'context' => $selection['context'], 'candidateInspections' => $candidates, 'candidateLimit' => 10,
        ];
    }

    public function prepare(User $user, array $input): array
    {
        $input = $this->contract->input($input);
        $inputHash = hash('sha256', CarbonMrvContract::encode([CarbonMrvContract::VERSION, $input]));
        try {
            [$id, $replayed] = DB::transaction(function () use ($user, $input, $inputHash): array {
                $selection = $this->selection($user, $input['importedPlotId'], true);
                $actor = $selection['actor'];
                $context = $selection['context'];
                $existing = CarbonMrvDossier::query()->where('user_id', $actor->getKey())
                    ->where('workspace_id', $this->workspace($actor))->where('request_key', $input['requestId'])
                    ->lockForUpdate()->first();
                if ($existing !== null) {
                    abort_unless(hash_equals($existing->input_hash, $inputHash), 409, 'O protocolo já pertence a outra preparação. Consulte a versão salva antes de iniciar uma nova.');
                    $this->representation($user, $existing, $context);

                    return [$existing->id, true];
                }
                abort_unless(hash_equals($context['version'], $input['contextVersion']), 409, 'A conta, a operação ou a geometria mudou. Consulte o contexto novamente antes de preparar o dossiê.');
                $evidence = array_map(fn (string $id): array => $this->evidence($user, $id, $context, true), $input['inspectionIds']);
                $this->assertSelection($user, $context, true);
                $revision = 1 + (int) CarbonMrvDossier::query()->where('user_id', $actor->getKey())
                    ->where('workspace_id', $this->workspace($actor))->where('plot_id', $input['importedPlotId'])->max('revision');
                $id = (string) Str::uuid();
                $now = CarbonImmutable::now('UTC');
                $payload = [
                    'schemaVersion' => CarbonMrvContract::VERSION, 'documentType' => CarbonMrvContract::TYPE,
                    'id' => $id, 'revision' => $revision, 'createdAt' => $now->toISOString(),
                    'status' => 'preparation_only', 'readiness' => 'blocked',
                    'context' => $context,
                    'declaration' => ['notes' => $input['notes'], 'declarationAccepted' => true],
                    'evidence' => $evidence,
                    'provenance' => [
                        'mode' => 'manual_preparation', 'recordedBy' => (string) $actor->getKey(),
                        'workspaceId' => (string) $this->workspace($actor), 'independentVerification' => 'absent',
                        'authenticity' => 'not_asserted',
                    ],
                    'checklist' => CarbonMrvContract::CHECKLIST, 'limitations' => CarbonMrvContract::LIMITATIONS,
                ];
                $json = CarbonMrvContract::encode($payload);
                $row = new CarbonMrvDossier;
                $row->forceFill([
                    'id' => $id, 'user_id' => $actor->getKey(), 'workspace_id' => $this->workspace($actor),
                    'operation_id' => $context['operation']['id'], 'plot_id' => $input['importedPlotId'],
                    'revision' => $revision, 'request_key' => $input['requestId'], 'input_hash' => $inputHash,
                    'context_version' => $context['version'], 'geometry_hash' => $context['plot']['geometryHash'],
                    'payload' => $json, 'payload_hash' => hash('sha256', $json), 'created_at' => $now, 'updated_at' => $now,
                ]);
                abort_unless($row->save(), 503, 'O banco não confirmou a persistência do dossiê preparatório.');
                foreach ($evidence as $item) {
                    $ref = new CarbonMrvEvidenceRef;
                    $ref->forceFill([
                        'dossier_id' => $id, 'inspection_id' => $item['id'], 'inspection_payload_hash' => $item['payloadHash'],
                        'document_id' => $item['pdf']['id'] ?? null, 'document_hash' => $item['pdf']['sha256'] ?? null,
                        'document_size' => $item['pdf']['size'] ?? null,
                    ]);
                    abort_unless($ref->save(), 503, 'O banco não confirmou a referência privada de evidência.');
                }
                $this->representation($user, $row, $context);
                $this->assertSelection($user, $context, true);

                return [$id, false];
            });

            return $this->detail($user, $id) + ['replayed' => $replayed];
        } catch (Throwable $error) {
            if ($error instanceof HttpExceptionInterface || $error instanceof ValidationException || $error instanceof IntegrationException) {
                throw $error;
            }
            Log::error('Falha ao persistir preparação privada de carbono/MRV.', ['exception' => $error::class]);
            throw new IntegrationException('A persistência do dossiê não foi confirmada. Consulte as versões e repita o mesmo protocolo; não presuma que houve gravação.');
        }
    }

    public function listing(User $user, string $plotId): array
    {
        $selection = $this->selection($user, $plotId);
        $query = CarbonMrvDossier::query()->where('user_id', $selection['actor']->getKey())
            ->where('workspace_id', $this->workspace($selection['actor']))->where('plot_id', $plotId)
            ->where('operation_id', $selection['context']['operation']['id']);
        $total = (clone $query)->count();
        $items = $query->with('evidenceReferences')->orderByDesc('revision')->limit(10)->get()
            ->map(function (CarbonMrvDossier $row) use ($user, $selection): array {
                $payload = $this->representation($user, $row, $selection['context']);

                return [
                    'id' => $payload['id'], 'revision' => $payload['revision'], 'createdAt' => $payload['createdAt'],
                    'status' => 'preparation_only', 'readiness' => 'blocked', 'contextMatches' => $payload['contextMatches'],
                    'evidenceCount' => count($payload['evidence']), 'payloadHash' => $payload['payloadHash'],
                ];
            })->all();
        $this->assertSelection($user, $selection['context']);

        return $this->envelope($this->actor($user)) + [
            'importedPlotId' => $plotId, 'dossiers' => $items, 'total' => $total, 'limit' => 10,
        ];
    }

    public function detail(User $user, string $id): array
    {
        $actor = $this->actor($user);
        $row = CarbonMrvDossier::query()->where('user_id', $actor->getKey())
            ->where('workspace_id', $this->workspace($actor))->whereKey($id)->first();
        abort_if($row === null, 404, 'Dossiê não encontrado nesta conta e workspace.');
        $selection = $this->selection($user, $row->plot_id);
        $payload = $this->representation($user, $row, $selection['context']);
        $this->assertSelection($user, $selection['context']);

        return $this->envelope($this->actor($user)) + ['dossier' => $payload];
    }

    private function selection(User $user, string $plotId, bool $lock = false): array
    {
        $actor = $this->actor($user, $lock);
        $operationId = DB::table('proagro_plots as plot')->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
            ->where('plot.id', $plotId)->where('operation.imported_by', $actor->getKey())
            ->where('operation.workspace_id', $this->workspace($actor))->value('operation.id');
        abort_unless(is_string($operationId), 404, 'Gleba não encontrada na carteira desta conta e workspace.');
        $operation = DB::table('proagro_operations')->where('id', $operationId)->where('imported_by', $actor->getKey())
            ->where('workspace_id', $this->workspace($actor));
        abort_if(($lock ? $operation->lockForUpdate() : $operation)->first(['id']) === null, 404);
        $plot = DB::table('proagro_plots')->where('id', $plotId)->where('operation_id', $operationId);
        $plot = ($lock ? $plot->lockForUpdate() : $plot)->first(['geometry_wkt']);
        abort_if($plot === null, 404);
        abort_unless(is_string($plot->geometry_wkt) && strlen($plot->geometry_wkt) <= 1048576, 409, 'A geometria importada não está disponível dentro do limite operacional de leitura.');
        $geometry = $this->geometry->parse($plot->geometry_wkt);
        abort_if($geometry === null, 409, 'A geometria importada precisa ser corrigida antes de preparar o contexto. Nenhuma validação fundiária foi realizada.');
        $base = $this->inspections->context($user, $operationId, $plotId)['context'];
        abort_unless(hash_equals($base['plot']['geometryHash'], hash('sha256', $plot->geometry_wkt)), 409, 'A geometria mudou durante a leitura. Consulte o contexto novamente.');
        $context = [
            'identity' => ['userId' => (string) $actor->getKey(), 'workspaceId' => (string) $this->workspace($actor), 'role' => $actor->role],
            'operation' => array_intersect_key($base['operation'], array_flip(['id', 'reference', 'financedCrop', 'city', 'state', 'status'])),
            'plot' => [
                'id' => $plotId, 'number' => $base['plot']['number'], 'geometry' => $geometry,
                'geometryHash' => hash('sha256', CarbonMrvContract::encode($geometry)),
                'importedGeometryHash' => $base['plot']['geometryHash'],
                'origin' => 'imported_portfolio', 'authenticity' => 'not_asserted', 'rights' => 'not_demonstrated',
            ],
            'inspectionContextVersion' => $base['version'],
        ];
        $context['version'] = hash('sha256', CarbonMrvContract::encode([CarbonMrvContract::VERSION, $context]));

        return ['actor' => $actor, 'context' => $context];
    }

    private function assertSelection(User $user, array $expected, bool $lock = false): void
    {
        $fresh = $this->selection($user, $expected['plot']['id'], $lock)['context'];
        abort_unless(hash_equals($expected['version'], $fresh['version']), 409, 'O contexto ou a identidade mudou durante a solicitação. Consulte novamente.');
    }

    private function evidence(User $user, string $id, array $context, bool $current, bool $includePdf = true): array
    {
        $row = $this->inspections->record($user, $id, DB::transactionLevel() > 0);
        abort_unless($row->operation_id === $context['operation']['id'] && $row->plot_id === $context['plot']['id'], 409, 'A evidência não pertence à operação e à gleba selecionadas.');
        if ($current) {
            abort_unless(hash_equals($row->context_version, $context['inspectionContextVersion'])
                && hash_equals($row->geometry_hash, $context['plot']['importedGeometryHash']), 409, 'A evidência pertence a outro contexto histórico. Registre uma vistoria atual antes de referenciá-la.');
        }
        $payload = $this->inspections->payload($row);
        $document = $includePdf ? $this->inspections->document($row) : null;
        $pdf = null;
        if ($document !== null) {
            abort_unless(config('filesystems.disks.local.driver') === 'local' && Str::isUuid($document->id), 409, 'A evidência exige armazenamento local privado válido.');
            $bytes = $this->inspectionPdf->download($user, $row->id)->getContent();
            abort_unless(is_string($bytes) && strlen($bytes) === $document->size
                && hash_equals($row->pdf_hash, hash('sha256', $bytes)), 409, 'A integridade dos bytes da evidência mudou. Nenhum dossiê foi considerado íntegro.');
            $pdf = ['id' => $document->id, 'sha256' => $row->pdf_hash, 'size' => $document->size];
        }

        return [
            'id' => $row->id, 'origin' => 'private_field_inspection', 'nature' => 'manual_declaration',
            'authenticity' => 'not_asserted', 'independentVerification' => 'absent',
            'visitDate' => $payload['declaration']['visitDate'], 'purpose' => $payload['declaration']['purpose'],
            'payloadHash' => $row->payload_hash, 'contextVersion' => $row->context_version,
            'geometryHash' => $row->geometry_hash, 'pdf' => $pdf,
        ];
    }

    private function representation(User $user, CarbonMrvDossier $row, array $current): array
    {
        abort_unless($row->user_id === (int) $user->getKey() && $row->workspace_id === $this->workspace($user)
            && $row->operation_id === $current['operation']['id'] && $row->plot_id === $current['plot']['id'], 404);
        abort_unless(is_string($row->payload) && hash_equals($row->payload_hash, hash('sha256', $row->payload)), 409, 'A integridade do dossiê salvo está inconsistente. A leitura foi bloqueada.');
        try {
            $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(409, 'O dossiê salvo possui formato inconsistente.');
        }
        abort_unless(is_array($payload) && ($payload['schemaVersion'] ?? null) === CarbonMrvContract::VERSION
            && ($payload['documentType'] ?? null) === CarbonMrvContract::TYPE && ($payload['id'] ?? null) === $row->id
            && ($payload['revision'] ?? null) === $row->revision && ($payload['createdAt'] ?? null) === $row->created_at->toISOString()
            && ($payload['status'] ?? null) === 'preparation_only' && ($payload['readiness'] ?? null) === 'blocked'
            && ($payload['checklist'] ?? null) === CarbonMrvContract::CHECKLIST && ($payload['limitations'] ?? null) === CarbonMrvContract::LIMITATIONS
            && ($payload['provenance'] ?? null) === [
                'mode' => 'manual_preparation', 'recordedBy' => (string) $row->user_id,
                'workspaceId' => (string) $row->workspace_id, 'independentVerification' => 'absent', 'authenticity' => 'not_asserted',
            ]
            && is_array($payload['context'] ?? null) && is_array($payload['declaration'] ?? null)
            && is_array($payload['evidence'] ?? null) && array_is_list($payload['evidence']) && count($payload['evidence']) <= 5,
            409, 'A identidade ou a natureza preparatória do dossiê está inconsistente.');
        $context = $payload['context'];
        $version = $context['version'] ?? null;
        unset($context['version']);
        abort_unless(is_string($version) && hash_equals($row->context_version, $version)
            && hash_equals($version, hash('sha256', CarbonMrvContract::encode([CarbonMrvContract::VERSION, $context])))
            && ($context['identity']['userId'] ?? null) === (string) $row->user_id
            && ($context['identity']['workspaceId'] ?? null) === (string) $row->workspace_id
            && ($context['operation']['id'] ?? null) === $row->operation_id && ($context['plot']['id'] ?? null) === $row->plot_id
            && ($context['plot']['geometryHash'] ?? null) === $row->geometry_hash
            && is_array($context['plot']['geometry'] ?? null)
            && hash_equals($row->geometry_hash, hash('sha256', CarbonMrvContract::encode($context['plot']['geometry'])))
            && $this->geometry->fromGeoJson($context['plot']['geometry']) === $context['plot']['geometry']
            && ($context['plot']['origin'] ?? null) === 'imported_portfolio'
            && ($context['plot']['authenticity'] ?? null) === 'not_asserted'
            && ($context['plot']['rights'] ?? null) === 'not_demonstrated',
            409, 'O snapshot privado do contexto está inconsistente.');
        $context['version'] = $version;
        $ids = array_column($payload['evidence'], 'id');
        try {
            $normalized = $this->contract->input([
                'importedPlotId' => $row->plot_id, 'requestId' => $row->request_key, 'contextVersion' => $version,
                'inspectionIds' => $ids, ...$payload['declaration'],
            ]);
        } catch (ValidationException) {
            abort(409, 'A declaração preparatória salva está inconsistente.');
        }
        abort_unless($payload['declaration'] === ['notes' => $normalized['notes'], 'declarationAccepted' => true]
            && $ids === $normalized['inspectionIds']
            && hash_equals($row->input_hash, hash('sha256', CarbonMrvContract::encode([CarbonMrvContract::VERSION, $normalized]))),
            409, 'O protocolo não corresponde à declaração preparatória salva.');
        $row->loadMissing('evidenceReferences');
        abort_unless($row->evidenceReferences->count() === count($ids), 409, 'As referências privadas de evidência estão inconsistentes.');
        foreach ($payload['evidence'] as $item) {
            $ref = $row->evidenceReferences->firstWhere('inspection_id', $item['id']);
            abort_unless($ref !== null && $ref->inspection_payload_hash === ($item['payloadHash'] ?? null)
                && $ref->document_id === ($item['pdf']['id'] ?? null) && $ref->document_hash === ($item['pdf']['sha256'] ?? null)
                && $ref->document_size === ($item['pdf']['size'] ?? null), 409, 'O vínculo privado da evidência está inconsistente.');
            $fresh = $this->evidence($user, $item['id'], $context, false, ($item['pdf'] ?? null) !== null);
            abort_unless($fresh === $item && $item['contextVersion'] === $context['inspectionContextVersion']
                && $item['geometryHash'] === $context['plot']['importedGeometryHash'], 409, 'A evidência referenciada mudou ou perdeu integridade. O dossiê não pode ser apresentado como íntegro.');
        }

        return $payload + [
            'payloadHash' => $row->payload_hash, 'contextMatches' => hash_equals($row->context_version, $current['version']),
            'integrity' => 'content_hashes_match', 'visibility' => 'private',
        ];
    }

    private function envelope(User $actor): array
    {
        return [
            'status' => 'ok', 'schemaVersion' => CarbonMrvContract::VERSION, 'documentType' => CarbonMrvContract::TYPE,
            'viewerId' => (string) $actor->getKey(), 'workspaceId' => (string) $this->workspace($actor),
            'checklist' => CarbonMrvContract::CHECKLIST, 'limitations' => CarbonMrvContract::LIMITATIONS,
        ];
    }

    private function workspace(User $user): int
    {
        return (int) ($user->owner_id ?? $user->getKey());
    }
}
