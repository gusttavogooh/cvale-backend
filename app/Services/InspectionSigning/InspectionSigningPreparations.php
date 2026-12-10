<?php

namespace App\Services\InspectionSigning;

use App\Exceptions\IntegrationException;
use App\Models\InspectionSigningEvent;
use App\Models\InspectionSigningPreparation;
use App\Models\User;
use App\Services\Inspections\FieldInspections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class InspectionSigningPreparations
{
    private const SOURCE_COLUMNS = [
        'inspection_id' => 'inspectionId', 'document_id' => 'documentId', 'document_sha256' => 'documentSha256',
        'inspection_payload_hash' => 'inspectionPayloadHash', 'context_version' => 'contextVersion', 'geometry_hash' => 'geometryHash',
    ];

    public function __construct(
        private FieldInspections $inspections,
        private InspectionSigningSource $sources,
        private InspectionSigningInput $input,
    ) {}

    public function show(User $user, string $inspectionId, string $documentId): array
    {
        return $this->run(function () use ($user, $inspectionId, $documentId): array {
            $source = $this->sources->resolve($user, $inspectionId, $documentId);
            $preparation = $this->query($user)->where('inspection_id', $inspectionId)->where('document_id', $documentId)->lockForUpdate()->first();

            return $this->result($user, $source, $preparation);
        });
    }

    public function save(User $user, string $inspectionId, string $documentId, array $input, ?string $preparationId = null): array
    {
        $data = $this->input->read($input, $preparationId !== null);
        $inputHash = hash('sha256', $this->encode([InspectionSigningInput::VERSION, $inspectionId, $documentId, $preparationId, $data]));

        return $this->run(function () use ($user, $inspectionId, $documentId, $preparationId, $data, $inputHash): array {
            $source = $this->sources->resolve($user, $inspectionId, $documentId, $data);
            $workspace = (int) ($user->owner_id ?? $user->getKey());
            $event = InspectionSigningEvent::query()->where('user_id', $user->getKey())->where('workspace_id', $workspace)
                ->where('request_key', $data['requestId'])->lockForUpdate()->first();
            if ($event !== null) {
                abort_unless(hash_equals($event->input_hash, $inputHash), 409,
                    'Este requestId já foi usado com outro conteúdo ou documento. Consulte a preparação antes de tentar outra alteração.');
                $preparation = $this->query($user)->whereKey($event->preparation_id)->lockForUpdate()->first();
                abort_if($preparation === null, 409, 'O protocolo existe, mas a preparação vinculada está indisponível. Não presuma êxito.');

                return $this->result($user, $source, $preparation) + [
                    'replayed' => true, 'requestId' => $data['requestId'], 'appliedVersion' => $event->state_version,
                ];
            }
            $now = CarbonImmutable::now('UTC');
            if ($preparationId === null) {
                abort_if($this->query($user)->where('inspection_id', $inspectionId)->where('document_id', $documentId)->exists(), 409,
                    'Já existe uma preparação local para este PDF. Consulte-a; não crie solicitações duplicadas.');
                $preparation = new InspectionSigningPreparation;
                $preparation->forceFill([
                    'id' => (string) Str::uuid(), 'user_id' => $user->getKey(), 'workspace_id' => $workspace,
                    'state_version' => 1, 'checklist' => $this->encode($this->input->initialChecklist()),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach (self::SOURCE_COLUMNS as $column => $key) {
                    $preparation->setAttribute($column, $source[$key]);
                }
                $action = 'prepared_locally';
            } else {
                $preparation = $this->query($user)->whereKey($preparationId)->lockForUpdate()->first();
                abort_if($preparation === null, 404, 'Preparação não encontrada para esta conta e workspace.');
                $this->verify($preparation, $source);
                abort_unless($preparation->state_version === $data['expectedVersion'], 409,
                    'As pendências mudaram em outra solicitação. Consulte a preparação antes de alterar o andamento.');
                abort_if($preparation->checklist === $this->encode($data['checklist']), 422, 'Nenhum andamento foi alterado.');
                $preparation->forceFill([
                    'state_version' => $preparation->state_version + 1,
                    'checklist' => $this->encode($data['checklist']), 'updated_at' => $now,
                ]);
                $action = 'planning_updated';
            }
            $preparation->state_hash = $this->stateHash($preparation);
            if (! $preparation->save()) {
                throw new IntegrationException('O banco não confirmou a preparação local. Consulte o registro e repita o mesmo requestId; nada foi enviado ou assinado.');
            }
            $event = new InspectionSigningEvent;
            $event->forceFill([
                'id' => (string) Str::uuid(), 'preparation_id' => $preparation->id,
                'user_id' => $user->getKey(), 'workspace_id' => $workspace,
                'request_key' => $data['requestId'], 'input_hash' => $inputHash, 'action' => $action,
                'state_version' => $preparation->state_version, 'state_hash' => $preparation->state_hash, 'created_at' => $now,
            ]);
            if (! $event->save()) {
                throw new IntegrationException('O banco não confirmou a auditoria local. A alteração não foi confirmada; nada foi enviado ou assinado.');
            }
            $this->inspections->actor($user, true);

            return $this->result($user, $source, $preparation) + [
                'replayed' => false, 'requestId' => $data['requestId'], 'appliedVersion' => $preparation->state_version,
            ];
        });
    }

    private function query(User $user): Builder
    {
        return InspectionSigningPreparation::query()->where('user_id', $user->getKey())
            ->where('workspace_id', (int) ($user->owner_id ?? $user->getKey()));
    }

    private function verify(InspectionSigningPreparation $row, array $source): array
    {
        foreach (self::SOURCE_COLUMNS as $column => $key) {
            abort_unless($row->getAttribute($column) === $source[$key], 409,
                'A preparação não corresponde ao PDF e contexto verificados. Consulte a vistoria e não reutilize esta referência.');
        }
        try {
            $checklist = json_decode($row->checklist, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($checklist) || $this->input->checklist($checklist) !== $checklist
                || $row->state_version < 1 || ! hash_equals($this->stateHash($row), $row->state_hash)) {
                throw new IntegrationException('A integridade da preparação local está inconsistente. Nada foi enviado ou assinado.');
            }
        } catch (JsonException|ValidationException) {
            throw new IntegrationException('As pendências locais salvas são inválidas. Nada foi enviado ou assinado.');
        }
        $latest = InspectionSigningEvent::query()->where('preparation_id', $row->id)->where('user_id', $row->user_id)
            ->where('workspace_id', $row->workspace_id)->orderByDesc('state_version')->first();
        if ($latest === null || $latest->state_version !== $row->state_version || ! hash_equals($latest->state_hash, $row->state_hash)) {
            throw new IntegrationException('A auditoria não confirmou a versão das pendências. Nada foi enviado ou assinado.');
        }

        return $checklist;
    }

    private function stateHash(InspectionSigningPreparation $row): string
    {
        return hash('sha256', $this->encode([
            InspectionSigningInput::VERSION, $row->id, $row->user_id, $row->workspace_id,
            ...array_map(fn (string $column) => $row->getAttribute($column), array_keys(self::SOURCE_COLUMNS)),
            $row->state_version, $row->checklist, $row->created_at->toISOString(), $row->updated_at->toISOString(),
        ]));
    }

    private function result(User $user, array $source, ?InspectionSigningPreparation $row): array
    {
        $preparation = null;
        if ($row !== null) {
            $checklist = $this->verify($row, $source);
            $missing = array_map(fn (string $code): array => [
                'code' => $code, 'status' => 'missing', 'planningStatus' => $checklist[$code], 'verification' => 'not_verified',
            ], InspectionSigningInput::REQUIREMENTS);
            $preparation = [
                'id' => $row->id, 'version' => $row->state_version, 'stateHash' => $row->state_hash,
                'createdAt' => $row->created_at->toISOString(), 'updatedAt' => $row->updated_at->toISOString(),
                'status' => count($missing) > 0 ? 'blocked_missing_inputs' : 'blocked_no_signing_flow',
                'dispatchStatus' => 'not_sent', 'signatureStatus' => 'not_collected', 'artStatus' => 'not_validated',
                'professionalIdentity' => 'not_verified', 'officialStatus' => 'not_an_official_report',
                'checklist' => $checklist, 'pendingRequirements' => $missing,
                'audit' => InspectionSigningEvent::query()->where('preparation_id', $row->id)
                    ->where('user_id', $row->user_id)->where('workspace_id', $row->workspace_id)
                    ->orderByDesc('state_version')->limit(20)->get()->map(fn (InspectionSigningEvent $event): array => [
                        'id' => $event->id, 'requestId' => $event->request_key, 'action' => $event->action,
                        'version' => $event->state_version, 'recordedAt' => $event->created_at->toISOString(),
                    ])->all(),
            ];
        }
        $actor = $this->inspections->actor($user, true);

        return [
            'status' => 'ok', 'schemaVersion' => InspectionSigningInput::VERSION,
            'viewerId' => (string) $actor->getKey(), 'workspaceId' => (string) ($actor->owner_id ?? $actor->getKey()),
            'mode' => 'local_preparation_only', 'source' => $source, 'preparation' => $preparation,
            'capabilities' => ['canSend' => false, 'canSign' => false, 'canValidateArt' => false, 'canIssueOfficialReport' => false],
            'limitations' => InspectionSigningInput::LIMITATIONS,
        ];
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function run(callable $work): array
    {
        try {
            return DB::transaction($work);
        } catch (Throwable $error) {
            if ($error instanceof HttpExceptionInterface || $error instanceof ValidationException || $error instanceof IntegrationException) {
                throw $error;
            }
            Log::error('Falha na preparação local de assinatura.', ['exception' => $error::class]);
            throw new IntegrationException('Não foi possível confirmar a preparação local e sua auditoria. Consulte o registro e repita o mesmo requestId. Nenhum PDF, envio, assinatura ou ART foi produzido.');
        }
    }
}
