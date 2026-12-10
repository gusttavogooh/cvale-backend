<?php

namespace App\Services\Inspections;

use App\Exceptions\IntegrationException;
use App\Models\FieldInspection;
use App\Models\FieldInspectionDocument;
use App\Models\User;
use App\Services\Proagro\PortfolioAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class FieldInspections
{
    public function __construct(private PortfolioAccess $access, private FieldInspectionInput $input) {}

    public function context(User $user, string $operationId, string $plotId): array
    {
        $context = $this->selection($user, $operationId, $plotId);
        $this->actor($user);

        return $this->envelope($context['actor']) + [
            'context' => $context['snapshot'],
            'limitations' => FieldInspectionInput::LIMITATIONS,
        ];
    }

    public function create(User $user, array $input): array
    {
        $declaration = $this->input->declaration($input);
        $operationId = strtolower($input['operationId']);
        $plotId = strtolower($input['plotId']);
        $requestKey = strtolower($input['requestId']);
        $expectedVersion = strtolower($input['contextVersion']);
        $inputHash = hash('sha256', $this->encode([
            FieldInspectionInput::VERSION, $operationId, $plotId, $expectedVersion, $declaration,
        ]));

        try {
            [$id, $replayed] = DB::transaction(function () use ($user, $operationId, $plotId, $requestKey, $expectedVersion, $inputHash, $declaration): array {
                $context = $this->selection($user, $operationId, $plotId, true);
                $actor = $context['actor'];
                $existing = FieldInspection::query()->where('user_id', $actor->getKey())
                    ->where('workspace_id', $this->workspace($actor))->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    abort_unless(hash_equals($existing->input_hash, $inputHash), 409, 'Este protocolo já foi salvo com outro conteúdo. Consulte o registro existente antes de criar outro.');
                    $this->payload($existing);

                    return [$existing->id, true];
                }
                abort_unless(hash_equals($context['snapshot']['version'], $expectedVersion), 409, 'A identidade ou os dados da operação/gleba mudaram. Atualize o formulário antes de registrar a vistoria.');
                $now = CarbonImmutable::now('UTC');
                $id = (string) Str::uuid();
                $payload = [
                    'schemaVersion' => FieldInspectionInput::VERSION,
                    'documentType' => FieldInspectionInput::TYPE,
                    'id' => $id,
                    'createdAt' => $now->toISOString(),
                    'context' => $context['snapshot'],
                    'declaration' => $declaration,
                    'provenance' => [
                        'mode' => 'manual_declaration',
                        'recordedBy' => ['id' => (string) $actor->getKey(), 'name' => $actor->name],
                        'workspaceId' => (string) $this->workspace($actor),
                        'visitVerification' => 'not_verified',
                        'professionalIdentity' => 'not_verified',
                        'signature' => 'not_collected',
                        'art' => 'not_collected',
                        'officialStatus' => 'not_an_official_report',
                        'limitations' => FieldInspectionInput::LIMITATIONS,
                    ],
                ];
                $json = $this->encode($payload);
                $inspection = new FieldInspection;
                $inspection->forceFill([
                    'id' => $id, 'user_id' => $actor->getKey(), 'workspace_id' => $this->workspace($actor),
                    'operation_id' => $operationId, 'plot_id' => $plotId, 'request_key' => $requestKey, 'input_hash' => $inputHash,
                    'context_version' => $expectedVersion, 'geometry_hash' => $context['snapshot']['plot']['geometryHash'],
                    'visit_date' => $declaration['visitDate'], 'payload' => $json, 'payload_hash' => hash('sha256', $json),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                if (! $inspection->save()) {
                    throw new IntegrationException('O banco não confirmou a gravação da vistoria. Nenhum PDF foi emitido.');
                }
                $this->record($user, $id, true);

                return [$id, false];
            });

            return $this->detail($user, $id) + ['replayed' => $replayed];
        } catch (Throwable $error) {
            if ($error instanceof HttpExceptionInterface || $error instanceof ValidationException || $error instanceof IntegrationException) {
                throw $error;
            }
            Log::error('Falha ao persistir a vistoria declaratória.', ['stage' => 'inspection_persistence', 'exception' => $error::class]);
            throw new IntegrationException('Não foi possível confirmar a persistência da vistoria. Consulte a lista e repita o mesmo protocolo; não presuma que houve gravação.');
        }
    }

    public function listing(User $user, string $operationId, string $plotId, int $page, int $pageSize): array
    {
        $context = $this->selection($user, $operationId, $plotId);
        $query = FieldInspection::query()->where('user_id', $context['actor']->getKey())
            ->where('workspace_id', $this->workspace($context['actor']))->where('operation_id', $operationId)->where('plot_id', $plotId);
        $total = (clone $query)->count();
        $rows = $query->with('document')->orderByDesc('created_at')->orderByDesc('id')
            ->offset(($page - 1) * $pageSize)->limit($pageSize)->get();
        $context = $this->selection($user, $operationId, $plotId);
        $items = $rows->map(function (FieldInspection $row) use ($context): array {
            $full = $this->representation($row, $context);

            return [
                'id' => $full['id'], 'visitDate' => $full['declaration']['visitDate'], 'createdAt' => $full['createdAt'],
                'visitorName' => $full['declaration']['visitorName'], 'purpose' => $full['declaration']['purpose'],
                'geometryMatches' => $full['geometryMatches'], 'contextMatches' => $full['contextMatches'],
                'payloadHash' => $full['payloadHash'], 'pdf' => $full['pdf'],
            ];
        })->all();
        $this->actor($user);

        return $this->envelope($context['actor']) + [
            'operationId' => $operationId, 'plotId' => $plotId, 'inspections' => $items,
            'pagination' => ['page' => $page, 'pageSize' => $pageSize, 'total' => $total, 'lastPage' => (int) ceil($total / $pageSize)],
        ];
    }

    public function detail(User $user, string $id): array
    {
        $row = $this->record($user, $id);
        $context = $this->selection($user, $row->operation_id, $row->plot_id);
        $inspection = $this->representation($row, $context);
        $this->actor($user);

        return $this->envelope($context['actor']) + ['inspection' => $inspection];
    }

    public function record(User $user, string $id, bool $lock = false): FieldInspection
    {
        $actor = $this->actor($user, $lock);
        $query = FieldInspection::query()->where('user_id', $actor->getKey())->where('workspace_id', $this->workspace($actor))->whereKey($id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($row === null, 404, 'Vistoria não encontrada para esta conta e workspace.');
        $this->selection($user, $row->operation_id, $row->plot_id, $lock);
        $this->payload($row);
        $this->actor($user, $lock);

        return $row;
    }

    public function assertCurrent(User $user, FieldInspection $row): void
    {
        $context = $this->selection($user, $row->operation_id, $row->plot_id, true);
        abort_unless(hash_equals($row->context_version, $context['snapshot']['version']), 409,
            'A operação ou a gleba mudou após o registro. O registro histórico continua legível; registre uma nova vistoria para emitir um novo PDF.');
    }

    public function payload(FieldInspection $row): array
    {
        if (! is_string($row->payload) || ! hash_equals($row->payload_hash, hash('sha256', $row->payload))) {
            throw new IntegrationException('A integridade da vistoria salva está inconsistente. Nenhum documento foi presumido ou emitido.');
        }
        try {
            $payload = json_decode($row->payload, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IntegrationException('A vistoria salva possui um formato inválido.');
        }
        if (! is_array($payload) || ($payload['schemaVersion'] ?? null) !== FieldInspectionInput::VERSION
            || ($payload['documentType'] ?? null) !== FieldInspectionInput::TYPE || ($payload['id'] ?? null) !== $row->id
            || ($payload['createdAt'] ?? null) !== $row->created_at->toISOString()
            || ($payload['context']['version'] ?? null) !== $row->context_version
            || ($payload['context']['operation']['id'] ?? null) !== $row->operation_id
            || ($payload['context']['plot']['id'] ?? null) !== $row->plot_id
            || ($payload['context']['plot']['geometryHash'] ?? null) !== $row->geometry_hash
            || ($payload['declaration']['visitDate'] ?? null) !== $row->visit_date
            || ($payload['provenance']['recordedBy']['id'] ?? null) !== (string) $row->user_id
            || ($payload['provenance']['workspaceId'] ?? null) !== (string) $row->workspace_id
            || ($payload['provenance']['mode'] ?? null) !== 'manual_declaration'
            || ($payload['provenance']['signature'] ?? null) !== 'not_collected'
            || ($payload['provenance']['art'] ?? null) !== 'not_collected'
            || ($payload['provenance']['professionalIdentity'] ?? null) !== 'not_verified'
            || ($payload['provenance']['visitVerification'] ?? null) !== 'not_verified'
            || ($payload['provenance']['officialStatus'] ?? null) !== 'not_an_official_report'
            || ($payload['provenance']['limitations'] ?? null) !== FieldInspectionInput::LIMITATIONS
            || ! is_array($payload['declaration'] ?? null)) {
            throw new IntegrationException('A identidade ou a proveniência da vistoria salva está inconsistente.');
        }
        try {
            $valid = $this->input->declaration($payload['declaration'], $row->created_at->setTimezone('America/Sao_Paulo')->toDateString());
        } catch (ValidationException) {
            throw new IntegrationException('As informações declaradas da vistoria salva estão inconsistentes.');
        }
        if ($valid !== $payload['declaration']) {
            throw new IntegrationException('O conteúdo declaratório salvo não corresponde ao contrato desta versão.');
        }

        return $payload;
    }

    public function document(FieldInspection $row): ?FieldInspectionDocument
    {
        if ($row->document_id === null && $row->pdf_hash === null) {
            return null;
        }
        $row->loadMissing('document');
        $file = $row->document;
        if (! $file instanceof FieldInspectionDocument || $file->trashed() || $row->pdf_hash === null
            || ! preg_match('/^[a-f0-9]{64}$/D', $row->pdf_hash)
            || $file->user_id !== $row->user_id || $file->owner_id !== $row->workspace_id
            || $file->source !== FieldInspectionInput::TYPE || $file->type !== 'file' || $file->mime !== 'application/pdf'
            || $file->storage_path !== 'user-files/'.$file->getKey() || $file->size < 1024 || $file->size > 8388608) {
            throw new IntegrationException('O vínculo privado do PDF está inconsistente. Nenhum novo documento foi presumido ou emitido.');
        }

        return $file;
    }

    public function actor(User $user, bool $lock = false): User
    {
        $actor = $lock ? $this->access->lockImporter($user) : User::query()->find($user->getKey());
        abort_unless($actor instanceof User && $actor->isAccountReady() && $actor->role !== 'superadmin', 403, 'Perfil sem acesso à vistoria operacional.');
        abort_unless($actor->role === $user->role && $actor->owner_id === $user->owner_id, 409, 'A conta ou o workspace mudou. Atualize a sessão antes de continuar.');

        return $actor;
    }

    public function envelope(User $actor): array
    {
        return [
            'status' => 'ok', 'schemaVersion' => FieldInspectionInput::VERSION, 'documentType' => FieldInspectionInput::TYPE,
            'viewerId' => (string) $actor->getKey(), 'workspaceId' => (string) $this->workspace($actor),
        ];
    }

    private function workspace(User $user): int
    {
        return (int) ($user->owner_id ?? $user->getKey());
    }

    private function selection(User $user, string $operationId, string $plotId, bool $lock = false): array
    {
        $actor = $this->actor($user, $lock);
        $query = DB::table('proagro_operations')->where('id', $operationId)->where('imported_by', $actor->getKey())
            ->where('workspace_id', $this->workspace($actor));
        $operation = ($lock ? $query->lockForUpdate() : $query)->first([
            'id', 'ref_bacen', 'associado_nome', 'cultura', 'cidade', 'uf', 'status',
        ]);
        abort_if($operation === null, 404, 'Operação/gleba não encontrada na carteira desta conta e workspace.');
        $plots = DB::table('proagro_plots')->where('id', $plotId)->where('operation_id', $operationId);
        $plot = ($lock ? $plots->lockForUpdate() : $plots)->first(['id', 'num_gleba', 'geometry_wkt']);
        abort_if($plot === null, 404, 'Operação/gleba não encontrada na carteira desta conta e workspace.');
        abort_unless(is_string($plot->geometry_wkt) && trim($plot->geometry_wkt) !== '', 409, 'A geometria importada da gleba está indisponível.');
        $snapshot = [
            'operation' => [
                'id' => $operation->id, 'reference' => $operation->ref_bacen, 'associateName' => $operation->associado_nome,
                'financedCrop' => $operation->cultura, 'city' => $operation->cidade, 'state' => $operation->uf, 'status' => $operation->status,
            ],
            'plot' => ['id' => $plot->id, 'number' => $plot->num_gleba, 'geometryHash' => hash('sha256', $plot->geometry_wkt)],
        ];
        $snapshot['version'] = hash('sha256', $this->encode([
            FieldInspectionInput::VERSION, $actor->getKey(), $this->workspace($actor), $actor->role, $snapshot,
        ]));

        return ['actor' => $actor, 'snapshot' => $snapshot];
    }

    private function representation(FieldInspection $row, array $context): array
    {
        $actor = $context['actor'];
        abort_unless($row->user_id === (int) $actor->getKey() && $row->workspace_id === $this->workspace($actor)
            && $row->operation_id === $context['snapshot']['operation']['id'] && $row->plot_id === $context['snapshot']['plot']['id'], 404);
        $payload = $this->payload($row);
        $file = $this->document($row);

        return $payload + [
            'payloadHash' => $row->payload_hash,
            'geometryMatches' => hash_equals($row->geometry_hash, $context['snapshot']['plot']['geometryHash']),
            'contextMatches' => hash_equals($row->context_version, $context['snapshot']['version']),
            'pdf' => $file === null ? ['status' => 'not_generated'] : [
                'status' => 'archived', 'documentId' => $file->id, 'name' => $file->name, 'size' => $file->size,
                'createdAt' => $file->created_at->toISOString(), 'sha256' => $row->pdf_hash, 'contentVerification' => 'on_download',
            ],
        ];
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
