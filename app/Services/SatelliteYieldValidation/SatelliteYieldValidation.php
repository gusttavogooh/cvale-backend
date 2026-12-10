<?php

namespace App\Services\SatelliteYieldValidation;

use App\Exceptions\IntegrationException;
use App\Models\SatelliteYieldValidationDossier;
use App\Models\User;
use App\Services\Inspections\FieldInspections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class SatelliteYieldValidation
{
    public const VERSION = 'satellite-yield-validation/1';

    public const LIMITATIONS = 'Preparação privada, não validação científica. Não foram fornecidos protocolo, modelo validado ou ground-truth legítimo. NDVI isolado, média municipal, documentos declaratórios e dados sintéticos não demonstram produtividade. Não há previsão, certificação, treinamento, aquisição de imagens ou aprovação automática.';

    public function __construct(private FieldInspections $inspections, private YieldValidationEvidence $evidence) {}

    public function actor(User $user, bool $lock = false): User
    {
        return $this->inspections->actor($user, $lock);
    }

    public function context(User $user, string $plotId): array
    {
        return DB::transaction(function () use ($user, $plotId): array {
            $selection = $this->selection($user, $plotId, true);
            $items = $this->evidence->candidates($selection['actor'], $selection['context']);
            $this->assertUnchanged($user, $selection);

            return $this->envelope($selection['actor']) + [
                'context' => $selection['context'], 'scientificInputs' => $this->scientificInputs(),
                'evidence' => $items, 'limitations' => self::LIMITATIONS,
            ];
        });
    }

    public function listing(User $user, string $plotId, int $page): array
    {
        $selection = $this->selection($user, $plotId);
        $this->ensureAvailable();
        $query = SatelliteYieldValidationDossier::query()->where('user_id', $selection['actor']->getKey())
            ->where('workspace_id', $this->workspace($selection['actor']))->where('operation_id', $selection['context']['operation']['id'])->where('plot_id', $plotId);
        $total = (clone $query)->count();
        $items = $query->orderByDesc('revision')->offset(($page - 1) * 10)->limit(10)->get()->map(function ($row) use ($selection): array {
            $payload = $this->payload($row);

            return [
                'id' => $row->id, 'revision' => $row->revision, 'createdAt' => $payload['createdAt'],
                'payloadHash' => $row->payload_hash, 'contextMatches' => hash_equals($row->context_version, $selection['context']['version']),
                'evidenceCount' => count($payload['evidence']), 'resultStatus' => 'blocked',
            ];
        })->all();
        $this->assertUnchanged($user, $selection);

        return $this->envelope($selection['actor']) + [
            'importedPlotId' => $plotId, 'dossiers' => $items,
            'pagination' => ['page' => $page, 'pageSize' => 10, 'total' => $total, 'lastPage' => (int) ceil($total / 10)],
        ];
    }

    public function prepare(User $user, array $input): array
    {
        $references = $input['evidence'];
        usort($references, fn (array $a, array $b): int => [$a['kind'], $a['id']] <=> [$b['kind'], $b['id']]);
        $normalized = [
            'importedPlotId' => strtolower($input['importedPlotId']), 'requestId' => strtolower($input['requestId']),
            'contextVersion' => strtolower($input['contextVersion']), 'evidence' => $references, 'limitationsAccepted' => true,
        ];
        $hash = hash('sha256', $this->encode([self::VERSION, $normalized]));
        try {
            [$id, $replayed] = DB::transaction(function () use ($user, $normalized, $hash): array {
                $selection = $this->selection($user, $normalized['importedPlotId'], true);
                $this->ensureAvailable();
                $actor = $selection['actor'];
                $query = SatelliteYieldValidationDossier::query()->where('user_id', $actor->getKey())->where('workspace_id', $this->workspace($actor));
                $existing = (clone $query)->where('request_key', $normalized['requestId'])->lockForUpdate()->first();
                if ($existing !== null) {
                    abort_unless(hash_equals($existing->input_hash, $hash), 409, 'Esta chave de preparação já foi usada com outro conteúdo. Consulte o dossiê existente.');
                    $this->payload($existing);

                    return [$existing->id, true];
                }
                abort_unless(hash_equals($selection['context']['version'], $normalized['contextVersion']), 409,
                    'O contexto ou a autorização da área mudou. Atualize os insumos antes de preparar outra versão.');
                $evidence = $this->evidence->selected($actor, $selection['context'], $normalized['evidence']);
                $this->assertUnchanged($user, $selection);
                $revision = (int) (clone $query)->where('plot_id', $normalized['importedPlotId'])->max('revision') + 1;
                $now = CarbonImmutable::now('UTC');
                $id = (string) Str::uuid();
                $payload = [
                    'schemaVersion' => self::VERSION, 'id' => $id, 'revision' => $revision,
                    'requestId' => $normalized['requestId'], 'createdAt' => $now->toISOString(),
                    'context' => $selection['context'],
                    'geometrySnapshot' => ['format' => 'WKT', 'content' => $selection['geometry'], 'status' => 'as_imported_not_independently_validated'],
                    'authorization' => [
                        'userId' => (string) $actor->getKey(), 'workspaceId' => (string) $this->workspace($actor),
                        'role' => $actor->role, 'scope' => 'same_user_same_workspace_imported_plot',
                    ],
                    'scientificInputs' => $this->scientificInputs(), 'evidence' => $evidence,
                    'resultStatus' => 'blocked', 'certificationStatus' => 'not_validated',
                    'purpose' => 'preparation_for_future_manual_validation', 'limitationsAccepted' => true, 'limitations' => self::LIMITATIONS,
                ];
                $json = $this->encode($payload);
                $row = new SatelliteYieldValidationDossier;
                $row->forceFill([
                    'id' => $id, 'user_id' => $actor->getKey(), 'workspace_id' => $this->workspace($actor),
                    'operation_id' => $selection['context']['operation']['id'], 'plot_id' => $normalized['importedPlotId'],
                    'revision' => $revision, 'request_key' => $normalized['requestId'], 'input_hash' => $hash,
                    'context_version' => $normalized['contextVersion'], 'geometry_hash' => $selection['context']['plot']['geometryHash'],
                    'payload' => $json, 'payload_hash' => hash('sha256', $json), 'created_at' => $now, 'updated_at' => $now,
                ]);
                if (! $row->save()) {
                    throw new IntegrationException('O banco não confirmou a preparação do dossiê.');
                }

                return [$id, false];
            });

            return $this->detail($user, $id) + ['replayed' => $replayed];
        } catch (Throwable $error) {
            if ($error instanceof HttpExceptionInterface || $error instanceof IntegrationException) {
                throw $error;
            }
            Log::error('Falha ao preparar o dossiê orbital privado.', ['exception' => $error::class]);
            throw new IntegrationException('Não foi possível confirmar a preparação. Consulte a lista e repita a mesma chave; não presuma que houve gravação.');
        }
    }

    public function detail(User $user, string $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            $actor = $this->actor($user, true);
            $this->ensureAvailable();
            $row = SatelliteYieldValidationDossier::query()->where('user_id', $actor->getKey())
                ->where('workspace_id', $this->workspace($actor))->whereKey($id)->first();
            abort_if($row === null, 404, 'Dossiê não encontrado nesta conta e workspace.');
            $selection = $this->selection($user, $row->plot_id, true);
            abort_unless($row->operation_id === $selection['context']['operation']['id'], 404);
            $payload = $this->payload($row);
            $references = array_map(fn (array $item): array => [
                'kind' => $item['kind'], 'id' => $item['id'], 'version' => $item['version'],
            ], $payload['evidence']);
            $verified = $this->evidence->selected($actor, $payload['context'], $references);
            abort_unless($verified === $payload['evidence'], 409, 'As referências salvas mudaram ou estão indisponíveis. O snapshot não foi revalidado.');
            $this->assertUnchanged($user, $selection);

            return $this->envelope($actor) + ['dossier' => $payload + [
                'payloadHash' => $row->payload_hash,
                'contextMatches' => hash_equals($row->context_version, $selection['context']['version']),
                'evidenceVerification' => 'verified_against_saved_versions',
            ]];
        });
    }

    private function selection(User $user, string $plotId, bool $lock = false): array
    {
        $actor = $this->actor($user, $lock);
        $query = DB::table('proagro_plots')->where('id', $plotId);
        $plot = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'operation_id', 'geometry_wkt']);
        abort_if($plot === null, 404, 'Área não encontrada nesta conta e workspace.');
        if ($lock) {
            DB::table('proagro_operations')->where('id', $plot->operation_id)->lockForUpdate()->first(['id']);
        }
        $context = $this->inspections->context($actor, $plot->operation_id, $plotId)['context'];
        abort_unless(is_string($plot->geometry_wkt) && hash_equals($context['plot']['geometryHash'], hash('sha256', $plot->geometry_wkt)), 409,
            'A geometria mudou durante a leitura da área. Atualize a preparação.');

        return ['actor' => $actor, 'context' => $context, 'geometry' => $plot->geometry_wkt];
    }

    private function assertUnchanged(User $user, array $selection): void
    {
        $current = $this->selection($user, $selection['context']['plot']['id']);
        abort_unless(hash_equals($selection['context']['version'], $current['context']['version']), 409,
            'A área ou a autorização mudou durante a solicitação. Atualize a preparação.');
    }

    private function payload(SatelliteYieldValidationDossier $row): array
    {
        abort_unless(is_string($row->payload) && hash_equals($row->payload_hash, hash('sha256', $row->payload)), 409, 'A integridade do dossiê salvo está inconsistente.');
        try {
            $payload = json_decode($row->payload, true, 48, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(409, 'O dossiê salvo possui um formato inconsistente.');
        }
        abort_unless(is_array($payload) && array_diff(array_keys($payload), [
            'schemaVersion', 'id', 'revision', 'requestId', 'createdAt', 'context', 'geometrySnapshot', 'authorization',
            'scientificInputs', 'evidence', 'resultStatus', 'certificationStatus', 'purpose', 'limitationsAccepted', 'limitations',
        ]) === [] && ($payload['schemaVersion'] ?? null) === self::VERSION
            && ($payload['id'] ?? null) === $row->id && ($payload['revision'] ?? null) === $row->revision
            && ($payload['requestId'] ?? null) === $row->request_key && ($payload['createdAt'] ?? null) === $row->created_at->toISOString()
            && ($payload['context']['version'] ?? null) === $row->context_version
            && ($payload['context']['plot']['id'] ?? null) === $row->plot_id
            && ($payload['context']['operation']['id'] ?? null) === $row->operation_id
            && ($payload['context']['plot']['geometryHash'] ?? null) === $row->geometry_hash
            && ($payload['authorization']['userId'] ?? null) === (string) $row->user_id
            && ($payload['authorization']['workspaceId'] ?? null) === (string) $row->workspace_id
            && ($payload['authorization']['scope'] ?? null) === 'same_user_same_workspace_imported_plot'
            && ($payload['geometrySnapshot']['format'] ?? null) === 'WKT'
            && ($payload['geometrySnapshot']['status'] ?? null) === 'as_imported_not_independently_validated'
            && is_string($payload['geometrySnapshot']['content'] ?? null)
            && hash_equals($row->geometry_hash, hash('sha256', $payload['geometrySnapshot']['content']))
            && ($payload['scientificInputs'] ?? null) === $this->scientificInputs()
            && ($payload['resultStatus'] ?? null) === 'blocked' && ($payload['certificationStatus'] ?? null) === 'not_validated'
            && ($payload['purpose'] ?? null) === 'preparation_for_future_manual_validation'
            && ($payload['limitationsAccepted'] ?? null) === true && ($payload['limitations'] ?? null) === self::LIMITATIONS
            && is_array($payload['evidence'] ?? null) && array_is_list($payload['evidence']) && count($payload['evidence']) <= 10,
            409, 'A identidade, a proveniência ou os bloqueios científicos do dossiê salvo estão inconsistentes.');

        return $payload;
    }

    private function scientificInputs(): array
    {
        return [
            'protocol' => ['status' => 'not_provided', 'version' => null, 'methodology' => null],
            'validatedModel' => ['status' => 'not_provided', 'version' => null],
            'groundTruth' => ['status' => 'not_provided', 'version' => null],
            'independentValidation' => ['status' => 'not_performed'],
        ];
    }

    private function ensureAvailable(): void
    {
        if (! Schema::hasTable('satellite_yield_validation_dossiers')) {
            throw new IntegrationException('A estrutura de persistência do preparo orbital ainda não está disponível. Nenhum resultado ou dossiê salvo foi presumido; a aplicação da migration depende da autorização operacional.');
        }
    }

    private function workspace(User $user): int
    {
        return (int) ($user->owner_id ?? $user->getKey());
    }

    private function envelope(User $actor): array
    {
        return [
            'status' => 'ok', 'schemaVersion' => self::VERSION,
            'viewerId' => (string) $actor->getKey(), 'workspaceId' => (string) $this->workspace($actor),
        ];
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
