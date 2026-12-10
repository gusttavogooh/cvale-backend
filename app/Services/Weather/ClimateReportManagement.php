<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ClimateReportManagement
{
    public const FORMAT = 'climate-report-management/1.0.0-laravel';

    public const PDF_STATUSES = ['all', 'linked', 'trashed', 'unlinked', 'inconsistent'];

    private const PDF_STATUS_SQL = "CASE
        WHEN report.file_id IS NULL THEN 'unlinked'
        WHEN file.id IS NULL OR file.user_id <> report.user_id
            OR file.type <> 'file' OR file.mime IS NULL OR file.mime <> 'application/pdf'
            OR file.source IS NULL OR file.source <> 'report' OR report.pdf_hash IS NULL THEN 'inconsistent'
        WHEN file.deleted_at IS NOT NULL THEN 'trashed'
        ELSE 'linked' END";

    public function __construct(private ClimateReports $reports) {}

    public function overview(User $user, array $input): array
    {
        $this->actor($user);
        $page = (int) ($input['page'] ?? 1);
        $pageSize = (int) ($input['pageSize'] ?? 10);
        $filters = [
            'issuedFrom' => $input['issuedFrom'] ?? null,
            'issuedTo' => $input['issuedTo'] ?? null,
            'pdfStatus' => $input['pdfStatus'] ?? 'all',
        ];
        $result = DB::transaction(function () use ($filters, $page, $pageSize): array {
            $query = $this->query($filters);
            $stats = (clone $query)->selectRaw(
                'COUNT(*) AS total_reports, COUNT(DISTINCT report.user_id) AS total_accounts,
                MIN(report.created_at) AS first_issued_at, MAX(report.created_at) AS last_issued_at'
            )->first();
            // Agrupa pela posição: o MariaDB não reconhece o CASE repetido no GROUP BY sob ONLY_FULL_GROUP_BY.
            $pdfs = (clone $query)->selectRaw(self::PDF_STATUS_SQL.' AS pdf_status, COUNT(*) AS total')
                ->groupByRaw('1')->pluck('total', 'pdf_status')->all();
            $summary = [
                'totalReports' => (int) $stats->total_reports,
                'totalAccounts' => (int) $stats->total_accounts,
                'pdfs' => array_map(fn (string $status): int => (int) ($pdfs[$status] ?? 0),
                    array_combine(array_slice(self::PDF_STATUSES, 1), array_slice(self::PDF_STATUSES, 1))),
                'firstIssuedAt' => $stats->first_issued_at === null ? null : $this->iso($stats->first_issued_at),
                'lastIssuedAt' => $stats->last_issued_at === null ? null : $this->iso($stats->last_issued_at),
            ];
            $rows = (clone $query)->orderByDesc('report.created_at')->orderByDesc('report.id')
                ->offset(($page - 1) * $pageSize)->limit($pageSize)->get([
                    'report.id', 'report.user_id', 'report.operation_id', 'report.plot_id',
                    'report.from_date', 'report.to_date', 'report.payload_hash', 'report.created_at',
                    DB::raw(self::PDF_STATUS_SQL.' AS pdf_status'),
                ]);
            $items = [];
            foreach ($rows as $row) {
                // Séries longas não devem manter todos os payloads da página em memória.
                $row->payload = DB::table('climate_occurrence_reports')->where('id', $row->id)->value('payload');
                if (! is_string($row->payload)) {
                    $this->invalid('missing_payload');
                }
                $items[] = $this->item($row, $this->reports->payload($row));
                unset($row->payload);
            }

            return [
                'summary' => $summary,
                'pagination' => ['page' => $page, 'pageSize' => $pageSize, 'totalPages' => (int) ceil($summary['totalReports'] / $pageSize)],
                'items' => $items,
            ];
        });
        $this->actor($user);

        return [
            'format' => self::FORMAT, 'scope' => 'all_accounts', 'viewerId' => (string) $user->getKey(),
            'generatedAt' => now('UTC')->toISOString(), 'filters' => $filters, ...$result,
            'verification' => ['reportPayload' => 'selected_page_sha256', 'archiveSnapshot' => 'not_rechecked', 'pdfContent' => 'not_checked'],
            'riskEvaluation' => 'not_evaluated', 'caveat' => ClimateReports::CAVEAT,
        ];
    }

    private function query(array $filters): Builder
    {
        $query = DB::table('climate_occurrence_reports as report')
            ->leftJoin('stored_files as file', 'file.id', '=', 'report.file_id');
        if ($filters['issuedFrom'] !== null) {
            $query->where('report.created_at', '>=', $filters['issuedFrom'].' 00:00:00');
        }
        if ($filters['issuedTo'] !== null) {
            $query->where('report.created_at', '<', CarbonImmutable::parse($filters['issuedTo'], 'UTC')->addDay()->format('Y-m-d H:i:s'));
        }
        if ($filters['pdfStatus'] !== 'all') {
            $query->whereRaw('('.self::PDF_STATUS_SQL.') = ?', [$filters['pdfStatus']]);
        }

        return $query;
    }

    private function item(object $row, array $payload): array
    {
        $operation = $payload['banking']['operation'] ?? null;
        $temporal = $payload['temporal'] ?? null;
        $evidence = $payload['climateEvidence'] ?? null;
        $provenance = $payload['provenance'] ?? null;
        $source = $payload['technicalSources'][0] ?? null;
        if (! is_array($operation) || ! is_array($temporal) || ! is_array($evidence) || ! is_array($provenance) || ! is_array($source)
            || ($operation['id'] ?? null) !== $row->operation_id || ($source['id'] ?? null) !== 'historical-model'
            || ! $this->day($row->from_date) || ! $this->day($row->to_date) || $row->from_date > $row->to_date) {
            $this->invalid('identity');
        }
        $requested = $evidence['requestedDays'] ?? null;
        $available = $evidence['availableDays'] ?? null;
        $days = (int) CarbonImmutable::parse($row->from_date, 'UTC')->diffInDays(CarbonImmutable::parse($row->to_date, 'UTC')) + 1;
        if (! is_int($requested) || $requested !== $days || ! is_int($available) || $available < 0 || $available > $requested
            || ($temporal['requestedDays'] ?? null) !== $requested || ($temporal['sampleCount'] ?? null) !== $available
            || ($evidence['coverageFrom'] ?? null) !== $row->from_date || ($evidence['coverageTo'] ?? null) !== $row->to_date
            || ($source['coverage']['from'] ?? null) !== $row->from_date || ($source['coverage']['to'] ?? null) !== $row->to_date
            || ! in_array($source['status'] ?? null, ['available', 'partial'], true)
            || ($source['status'] === 'available' && $available !== $requested)) {
            $this->invalid('coverage');
        }
        $retrievedAt = $provenance['retrievedAt'] ?? null;
        $snapshotId = $provenance['snapshotId'] ?? null;
        $snapshotHash = $provenance['snapshotHash'] ?? null;
        if (! $this->timestamp($retrievedAt) || ($source['retrievedAt'] ?? null) !== $retrievedAt
            || ! is_string($snapshotId) || ! Str::isUuid($snapshotId)
            || ! is_string($snapshotHash) || ! preg_match('/^[a-f0-9]{64}$/D', $snapshotHash)
            || ($payload['traceability'][0]['reference'] ?? null) !== $snapshotHash) {
            $this->invalid('provenance');
        }
        $document = $operation['documentMasked'] ?? null;
        if ($document === 'Não informado') {
            $document = null;
        }
        if ($document !== null && (! is_string($document) || ! preg_match('/^[0-9*.\-\/]{1,32}$/D', $document)
            || substr_count($document, '*') < 3 || strlen(preg_replace('/\D/', '', $document)) > 5)) {
            $this->invalid('document_mask');
        }

        return [
            'id' => $row->id, 'accountId' => (string) $row->user_id, 'issuedAt' => $this->iso($row->created_at),
            'refBacen' => $this->text($operation['refBacen'] ?? null, 160),
            'associateName' => $this->text($operation['associateName'] ?? null, 255), 'documentMasked' => $document,
            'state' => $this->text($operation['state'] ?? null, 2),
            'plotNumber' => $this->requiredText($payload['banking']['plotNumber'] ?? null, 80),
            'period' => ['fromDate' => $row->from_date, 'toDate' => $row->to_date],
            'coverage' => [
                'status' => $source['status'] === 'available' ? 'complete' : 'partial',
                'requestedDays' => $requested, 'availableDays' => $available, 'missingDays' => $requested - $available,
            ],
            'pdfStatus' => $row->pdf_status,
            'provenance' => [
                'provider' => $this->requiredText($source['provider'] ?? null, 200),
                'model' => $this->requiredText($evidence['historicalModel'] ?? null, 200),
                'retrievedAt' => $retrievedAt, 'timezone' => $this->requiredText($provenance['timezone'] ?? null, 100),
                'snapshotId' => $snapshotId, 'snapshotHash' => $snapshotHash, 'reportHash' => $row->payload_hash,
            ],
        ];
    }

    private function actor(User $user): void
    {
        $actor = User::query()->find($user->getKey());
        abort_unless($actor !== null && $actor->isAccountReady() && $actor->role === 'superadmin',
            403, 'Somente superadministradores ativos e aprovados podem consultar a gestão global de relatórios climáticos.');
        abort_unless($user->role === $actor->role, 409, 'O perfil da conta mudou. Atualize a sessão.');
    }

    private function text(mixed $value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || mb_strlen($value) > $max) {
            $this->invalid('text');
        }

        return $value;
    }

    private function requiredText(mixed $value, int $max): string
    {
        $text = $this->text($value, $max);
        if ($text === null || trim($text) === '') {
            $this->invalid('required_text');
        }

        return $text;
    }

    private function day(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    private function timestamp(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\.\d{6}Z$/D', $value)
            && $this->day(substr($value, 0, 10));
    }

    private function iso(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    private function invalid(string $stage): never
    {
        Log::error('Metadados da gestão de relatórios climáticos inconsistentes.', ['stage' => $stage]);
        throw new IntegrationException('Um relatório climático salvo possui metadados inconsistentes. Nenhum indicador foi presumido.');
    }
}
