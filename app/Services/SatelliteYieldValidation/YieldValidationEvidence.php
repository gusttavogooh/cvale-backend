<?php

namespace App\Services\SatelliteYieldValidation;

use App\Exceptions\IntegrationException;
use App\Models\FieldInspection;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Inspections\FieldInspectionInput;
use App\Services\Inspections\FieldInspections;
use App\Services\Weather\ClimateReports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class YieldValidationEvidence
{
    public function __construct(private FieldInspections $inspections, private ClimateReports $reports) {}

    public function candidates(User $user, array $context): array
    {
        $operationId = $context['operation']['id'];
        $plotId = $context['plot']['id'];
        $workspaceId = $user->owner_id ?? $user->getKey();
        $inspections = FieldInspection::query()->where('user_id', $user->getKey())->where('workspace_id', $workspaceId)
            ->where('operation_id', $operationId)->where('plot_id', $plotId)->whereNotNull('document_id')
            ->orderByDesc('created_at')->orderBy('id')->limit(11)->pluck('id');
        $reports = DB::table('climate_occurrence_reports')->where('user_id', $user->getKey())
            ->where('operation_id', $operationId)->where('plot_id', $plotId)->whereNotNull('file_id')
            ->orderByDesc('created_at')->orderBy('id')->limit(11)->pluck('id');
        $items = [];
        $excluded = 0;
        foreach (['field_inspection' => $inspections, 'climate_report' => $reports] as $kind => $ids) {
            foreach ($ids->take(10) as $id) {
                try {
                    $items[] = $this->resolve($user, $context, $kind, $id);
                } catch (IntegrationException|HttpExceptionInterface) {
                    $excluded++;
                }
            }
        }

        return [
            'items' => $items, 'hasMore' => $inspections->count() > 10 || $reports->count() > 10,
            'excludedCount' => $excluded,
            'scope' => 'existing_archived_documents_only',
        ];
    }

    public function selected(User $user, array $context, array $references): array
    {
        $items = [];
        foreach ($references as $reference) {
            $item = $this->resolve($user, $context, $reference['kind'], $reference['id']);
            abort_unless(hash_equals($item['version'], $reference['version']), 409,
                'Uma evidência mudou desde a consulta. Atualize os insumos antes de preparar o dossiê.');
            $items[] = $item;
        }

        return $items;
    }

    private function resolve(User $user, array $context, string $kind, string $id): array
    {
        if ($kind === 'field_inspection') {
            $row = $this->inspections->record($user, $id, true);
            $this->samePlot($row, $context);
            $this->inspections->assertCurrent($user, $row);
            $file = $this->inspections->document($row);
            abort_if($file === null, 409, 'A vistoria selecionada não possui um PDF privado arquivado.');
            $recordVersion = FieldInspectionInput::VERSION;
            $contextVersion = $row->context_version;
            $payloadHash = $row->payload_hash;
            $pdfHash = $row->pdf_hash;
            $source = FieldInspectionInput::TYPE;
            $seriesHash = null;
        } else {
            abort_unless($kind === 'climate_report', 422, 'Tipo de evidência não permitido.');
            $row = $this->reports->record($user, $id);
            $this->samePlot($row, $context);
            $this->reports->assertCurrent($user, $row, true);
            $this->reports->series($row);
            $file = StoredFile::query()->where('user_id', $user->getKey())
                ->where('owner_id', $user->owner_id ?? $user->getKey())->lockForUpdate()->find($row->file_id);
            abort_if($file === null, 409, 'O relatório não possui um PDF arquivado nesta conta e workspace.');
            $recordVersion = 'climate-report-v1';
            $contextVersion = $row->input_version;
            $payloadHash = $row->payload_hash;
            $pdfHash = $row->pdf_hash;
            $source = 'report';
            $seriesHash = $row->series_hash;
        }
        $this->verifyDocument($user, $file, $pdfHash, $source);
        $item = [
            'kind' => $kind, 'id' => $id, 'recordVersion' => $recordVersion, 'contextVersion' => $contextVersion,
            'payloadSha256' => $payloadHash, 'seriesSha256' => $seriesHash,
            'geometryHash' => $row->geometry_hash,
            'document' => [
                'id' => $file->id, 'name' => $file->name, 'mime' => $file->mime, 'size' => $file->size,
                'sha256' => $pdfHash, 'updatedAt' => $file->updated_at->toISOString(),
            ],
            'use' => 'manual_review_only_not_ground_truth',
        ];
        $item['version'] = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $item;
    }

    private function samePlot(object $row, array $context): void
    {
        abort_unless($row->operation_id === $context['operation']['id'] && $row->plot_id === $context['plot']['id'], 404,
            'Evidência não encontrada para esta área da carteira.');
        abort_unless(hash_equals($row->geometry_hash, $context['plot']['geometryHash']), 409,
            'A evidência não corresponde à geometria atual da gleba.');
    }

    private function verifyDocument(User $user, StoredFile $file, ?string $hash, string $source): void
    {
        abort_unless($file->user_id === (int) $user->getKey() && $file->owner_id === (int) ($user->owner_id ?? $user->getKey())
            && ! $file->trashed() && $file->type === 'file' && $file->mime === 'application/pdf' && $file->source === $source
            && Str::isUuid($file->getKey()) && $file->updated_at !== null
            && $file->storage_path === 'user-files/'.$file->getKey() && $file->size > 0 && $file->size <= 8388608
            && is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash), 409,
            'O vínculo, a versão ou a identidade da evidência privada está inconsistente.');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file->storage_path) && $disk->size($file->storage_path) === $file->size, 409,
            'O conteúdo da evidência privada está ausente ou mudou de tamanho.');
        $stream = $disk->readStream($file->storage_path);
        abort_unless(is_resource($stream), 409, 'Não foi possível verificar a evidência privada.');
        try {
            $digest = hash_init('sha256');
            $size = hash_update_stream($digest, $stream);
            abort_unless($size === $file->size && hash_equals($hash, hash_final($digest)), 409,
                'O conteúdo da evidência privada mudou. A referência não foi aceita nem reconfirmada.');
        } finally {
            fclose($stream);
        }
    }
}
