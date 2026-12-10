<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class RetentionPreview
{
    public const FORMAT = 'retention-preview/1.0.0-laravel';

    public const MAX_DAYS = 3650;

    public const DEFAULT_LIMIT = 250;

    public const MAX_LIMIT = 1000;

    public const MAX_DURATION_MS = 5000;

    public const MAX_QUERY_MS = 500;

    private Connection $db;

    private array $schema = [];

    private int $startedAt;

    private CarbonImmutable $cutoff;

    private int $limit;

    public function preview(User $viewer, int $days, int $limit = self::DEFAULT_LIMIT): array
    {
        abort_unless($viewer->role === 'superadmin' && $viewer->isAccountReady(), 403);
        if ($days < 1 || $days > self::MAX_DAYS || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException('Parâmetros fora dos limites da simulação.');
        }
        $this->startedAt = hrtime(true);
        $this->schema = [];
        $this->db = DB::connection();
        if (! in_array($this->db->getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Banco não suportado pela prévia.');
        }
        $this->limit = $limit;
        $generated = CarbonImmutable::now('UTC');
        $this->cutoff = $generated->subDays($days);

        $categories = $this->files();
        foreach ($this->sources() as $source) {
            $categories[] = $this->source($source);
        }
        $this->budget();

        return [
            'format' => self::FORMAT,
            'mode' => 'simulation_only',
            'scope' => 'all_accounts_supported_sources',
            'viewerId' => (string) $viewer->getKey(),
            'generatedAt' => $generated->toISOString(),
            'cutoffAt' => $this->cutoff->toISOString(),
            'policyStatus' => 'undefined',
            'legalHolds' => 'not_assessed',
            'canDelete' => false,
            'simulation' => [
                'days' => $days, 'limitPerSource' => $limit, 'comparison' => 'strictly_before',
                'maxDurationMs' => self::MAX_DURATION_MS, 'maxQueryMs' => self::MAX_QUERY_MS,
            ],
            'status' => collect($categories)->every(fn (array $category): bool => $category['status'] === 'available' && $category['complete'])
                ? 'complete' : 'partial',
            'categories' => $categories,
            'limitations' => [
                'Prazo apenas desta consulta; não existe política de retenção aprovada nem configuração persistida.',
                'Candidatos hipotéticos indicam somente idade. Todos permanecem bloqueados por política indefinida e exclusões legais não avaliadas.',
                'Contagens e bytes se referem somente à janela consultada, ordenada pela chave de cada fonte; não são estimativas do restante.',
                'Bloqueios contam candidatos com vínculos conhecidos, não o número de vínculos, e podem se sobrepor. Conteúdo privado e novas categorias não são inspecionados; ausência de vínculo conhecido não autoriza exclusão.',
                'Bytes de campos do banco não incluem índices, páginas, compressão ou overhead. Arquivos declarados e seus blobs se sobrepõem: não some categorias.',
                'Somente metadados de blobs vinculados e locais são aferidos, sem abrir conteúdo, listar diretórios ou seguir links. Órfãos, avatares, logs e storage externo não são inventariados.',
                'O vencimento de um marcador de foto não significa vencimento do arquivo. TTL e regras LRU existentes não são alterados nem executados pela prévia.',
                'Leituras não formam um snapshot transacional; alterações concorrentes podem mudar os agregados. O orçamento é conferido entre etapas; SELECTs MySQL têm limite próprio.',
            ],
        ];
    }

    private function files(): array
    {
        $specs = [
            ['files', 'Arquivos gerais', 'files', 'updated_at', 'declared_file_bytes'],
            ['documents', 'Documentos e relatórios', 'documents', 'updated_at', 'declared_file_bytes'],
            ['photos', 'Fotos e imagens privadas', 'photos', 'updated_at', 'declared_file_bytes'],
            ['folders', 'Pastas e hierarquia', 'files', 'updated_at', 'unknown'],
            ['linked_blobs', 'Blobs locais vinculados', 'files', 'file_mtime', 'physical_file_bytes'],
        ];
        $required = ['id', 'type', 'source', 'mime', 'size', 'folder', 'property_id', 'storage_path', 'updated_at', 'deleted_at'];
        $availability = $this->availability('stored_files', $required);
        if ($availability !== null) {
            return array_map(fn (array $spec): array => $this->category($spec, $availability), $specs);
        }
        $query = $this->query('stored_files', 'id', 'updated_at')
            ->addSelect(['s.type', 's.source', 's.mime', 's.size', 's.storage_path', 's.deleted_at']);
        [$referenceSql, $unknown] = $this->references([
            ['stored_files', 'folder'], ['stored_file_shares', 'file_id'], ['stored_file_views', 'file_id'],
            ['stored_file_share_notifications', 'file_id'], ['climate_occurrence_reports', 'file_id'],
            ['fire_photo_reports', 'stored_file_id'],
        ], 'id');
        $query->selectRaw("CASE WHEN s.folder IS NOT NULL OR s.property_id IS NOT NULL OR ($referenceSql) THEN 1 ELSE 0 END AS referenced");
        [$rows, $complete] = $this->rows($query, 'id');
        $buckets = ['files' => [], 'documents' => [], 'photos' => [], 'folders' => []];
        foreach ($rows as $row) {
            $mime = strtolower((string) $row->mime);
            $kind = match (true) {
                $row->type === 'folder' => 'folders',
                $row->source === 'fire-photo' || str_starts_with($mime, 'image/') => 'photos',
                $row->source === 'report' || $mime === 'application/pdf'
                    || str_contains($mime, 'word') || str_contains($mime, 'spreadsheet')
                    || str_contains($mime, 'excel') || str_contains($mime, 'opendocument') => 'documents',
                default => 'files',
            };
            $row->measured_bytes = $kind === 'folders' ? null : $row->size;
            $row->dependency_unknown = $unknown || ! (bool) $row->referenced;
            $row->state_blocked = $kind === 'folders' || $row->deleted_at !== null;
            $buckets[$kind][] = $row;
        }
        $result = [];
        foreach (array_slice($specs, 0, 4) as $spec) {
            $result[] = $this->category($spec, 'available', $this->summarize($buckets[$spec[0]]), $complete,
                'Janela compartilhada do cadastro de arquivos, incluindo lixeira. Tamanho declarado não comprova existência do blob. Fotos não usam o TTL de marcadores. Vínculos conhecidos e incertezas são bloqueios, não permissão de exclusão.');
        }
        $result[] = $this->blobs($specs[4], $rows, $complete);

        return $result;
    }

    private function sources(): array
    {
        return [
            [
                'spec' => ['conversations', 'Conversas do assistente', 'conversations', 'updated_at', 'unknown'],
                'table' => 'ai_conversations', 'key' => 'id', 'age' => 'updated_at', 'bytes' => [],
                'refs' => [['ai_messages', 'conversation_id']], 'unknown' => true,
                'note' => 'Somente metadados das conversas; conteúdo e títulos não são lidos. Mensagens são contadas separadamente.',
            ],
            [
                'spec' => ['messages', 'Mensagens do assistente', 'conversations', 'created_at', 'database_field_bytes'],
                'table' => 'ai_messages', 'key' => 'id', 'age' => 'created_at', 'bytes' => ['content', 'image_url'],
                'linked' => 'conversation_id',
                'note' => 'Bytes calculados no banco sem retornar conteúdo ou imagem. Mensagens permanecem vinculadas à conversa.',
            ],
            [
                'spec' => ['database_cache', 'Cache técnico do banco', 'technical_caches', 'expired_at', 'database_field_bytes'],
                'table' => 'cache', 'key' => 'key', 'age' => 'expiration', 'epoch' => true, 'bytes' => ['value'], 'unknown' => true,
                'note' => 'Idade significa tempo desde a expiração, não desde a criação. Dependências por chaves ou payload não foram verificadas. Leitura direta, sem acionar expiração ou LRU.',
            ],
            [
                'spec' => ['copernicus_cache', 'Cache orbital técnico', 'technical_caches', 'last_used_at', 'declared_payload_bytes'],
                'table' => 'copernicus_insights_cache_entries', 'key' => 'key', 'age' => 'last_used_at',
                'size' => 'size_bytes', 'bytes' => [], 'linked' => 'receipt_id', 'unknown' => true,
                'note' => 'Último uso registrado não comprova ausência de referências. Recibos são protegidos e vínculos embutidos não são inspecionados. Nenhuma regra LRU é executada.',
            ],
            [
                'spec' => ['climate_evidence', 'Evidências climáticas históricas', 'jobs_evidence', 'retrieved_at', 'database_field_bytes'],
                'table' => 'climate_archive_snapshots', 'key' => 'id', 'age' => 'retrieved_at', 'bytes' => ['payload'],
                'refs' => [['climate_scan_job_plots', 'snapshot_id'], ['climate_archive_findings', 'snapshot_id']], 'unknown' => true,
                'note' => 'Evidência, não cache descartável. Vínculos de jobs e achados são contados; referências em relatórios privados não são inspecionadas. Expiração técnica não libera a evidência.',
            ],
            [
                'spec' => ['official_weather_histories', 'Históricos meteorológicos oficiais persistidos', 'jobs_evidence', 'retrieved_at', 'database_field_bytes'],
                'table' => 'official_weather_histories', 'key' => 'id', 'age' => 'retrieved_at', 'bytes' => ['payload'],
                'linked' => 'area_id', 'unknown' => true,
                'note' => 'Fonte dedicada, distinta dos snapshots modelados. Vínculo lógico com a área é protegido mesmo sem FK para gleba. Bytes do payload calculados no banco, sem retornar seu conteúdo. Política indefinida e revisão legal obrigatória.',
            ],
            [
                'spec' => ['field_inspections', 'Vistorias declaradas persistidas', 'jobs_evidence', 'updated_at', 'database_field_bytes'],
                'table' => 'field_inspections', 'key' => 'id', 'age' => 'updated_at', 'bytes' => ['payload'],
                'linked' => ['operation_id', 'plot_id', 'document_id'], 'unknown' => true,
                'refs' => [['carbon_mrv_evidence_refs', 'inspection_id'], ['inspection_signing_preparations', 'inspection_id']],
                'note' => 'Vínculos com operação, gleba, documento, preparação de assinatura ou referências MRV reconhecidas são protegidos. Payloads e hashes privados não são retornados. Os PDFs são inventariados separadamente na tabela dedicada, sem duplicação em stored_files. Política indefinida e revisão legal obrigatória.',
            ],
            [
                'spec' => ['field_inspection_documents', 'PDFs dedicados de vistorias', 'documents', 'updated_at', 'declared_file_bytes'],
                'table' => 'field_inspection_documents', 'key' => 'id', 'age' => 'updated_at', 'size' => 'size', 'bytes' => [],
                'refs' => [
                    ['field_inspections', 'document_id'], ['carbon_mrv_evidence_refs', 'document_id'],
                    ['inspection_signing_preparations', 'document_id'],
                ],
                'blockedIfNotNull' => 'deleted_at', 'unknown' => true,
                'note' => 'Tabela dedicada, incluindo lixeira: não é stored_files. Referências document_id de vistorias, preparações de assinatura ou MRV reconhecidas são holds, inclusive para PDFs na lixeira. Bytes apenas declarados; blobs não são abertos nem aferidos por linked_blobs. Política indefinida e revisão legal obrigatória, mesmo sem vínculo conhecido.',
            ],
            [
                'spec' => ['satellite_yield_validation_dossiers', 'Dossiês privados de validação da produtividade', 'jobs_evidence', 'updated_at', 'database_field_bytes'],
                'table' => 'satellite_yield_validation_dossiers', 'key' => 'id', 'age' => 'updated_at', 'bytes' => ['payload'],
                'linked' => ['operation_id', 'plot_id'], 'unknown' => true,
                'note' => 'Dossiês preparatórios versionados, sem estimativa quantitativa. Somente bytes do payload e vínculos relacionais são aferidos. Referências embutidas a documentos e relatórios não são inspecionadas; permanecem dependências desconhecidas e todos os candidatos bloqueados.',
            ],
            [
                'spec' => ['inspection_signing_preparations', 'Preparações privadas de assinatura', 'jobs_evidence', 'updated_at', 'database_field_bytes'],
                'table' => 'inspection_signing_preparations', 'key' => 'id', 'age' => 'updated_at', 'bytes' => ['checklist'],
                'linked' => ['inspection_id', 'document_id'],
                'refs' => [['inspection_signing_events', 'preparation_id']], 'unknown' => true,
                'note' => 'Preparações e seus vínculos a vistoria, PDF e eventos são protegidos. O conteúdo do checklist e hashes privados não são retornados. A preparação não é assinatura, ART ou documento oficial; nenhuma política de exclusão foi aprovada.',
            ],
            [
                'spec' => ['inspection_signing_events', 'Eventos de preparação de assinatura', 'jobs_evidence', 'created_at', 'unknown'],
                'table' => 'inspection_signing_events', 'key' => 'id', 'age' => 'created_at', 'bytes' => [],
                'linked' => 'preparation_id', 'unknown' => true,
                'note' => 'Eventos auditáveis vinculados à preparação. Somente idade, contagens e vínculo são examinados, sem ler ações, protocolos ou hashes privados. Idade não autoriza exclusão.',
            ],
            [
                'spec' => ['carbon_mrv_dossiers', 'Dossiês preparatórios de carbono e MRV', 'jobs_evidence', 'updated_at', 'database_field_bytes'],
                'table' => 'carbon_mrv_dossiers', 'key' => 'id', 'age' => 'updated_at', 'bytes' => ['payload'],
                'linked' => ['operation_id', 'plot_id'],
                'refs' => [['carbon_mrv_evidence_refs', 'dossier_id']], 'unknown' => true,
                'note' => 'Dossiês privados versionados, sem cálculo, créditos ou certificação. Vínculos à carteira e às referências normalizadas são protegidos. Apenas bytes do payload são calculados no banco; conteúdo e hashes não são retornados.',
            ],
            [
                'spec' => ['carbon_mrv_evidence_refs', 'Referências privadas dos dossiês MRV', 'jobs_evidence', 'updated_at', 'unknown'],
                'table' => 'carbon_mrv_evidence_refs', 'key' => 'id', 'age' => 'updated_at', 'bytes' => [],
                'linked' => ['dossier_id', 'inspection_id', 'document_id'], 'unknown' => true,
                'note' => 'Referências relacionais a dossiês, vistorias e PDFs são holds conhecidos. Conteúdo, hashes e identidade das evidências não são retornados. Não há expurgo nem política de retenção aprovada.',
            ],
            [
                'spec' => ['climate_reports', 'Relatórios climáticos persistidos', 'jobs_evidence', 'updated_at', 'database_field_bytes'],
                'table' => 'climate_occurrence_reports', 'key' => 'id', 'age' => 'updated_at',
                'bytes' => ['payload', 'series_payload'], 'linked' => 'operation_id', 'unknown' => true,
                'note' => 'Relatórios e séries vinculados a operações. PDFs constam também nos documentos; referências internas e exigências legais não foram avaliadas.',
            ],
            [
                'spec' => ['photo_evidence', 'Registros de evidência fotográfica', 'jobs_evidence', 'updated_at', 'database_field_bytes'],
                'table' => 'fire_photo_reports', 'key' => 'id', 'age' => 'updated_at',
                'bytes' => ['detections', 'analysis'], 'linked' => 'stored_file_id', 'unknown' => true,
                'note' => 'Registro e arquivo da foto são objetos distintos. Idade ou desaparecimento do marcador no mapa não autorizam exclusão.',
            ],
            [
                'spec' => ['climate_jobs', 'Jobs de histórico climático', 'jobs_evidence', 'updated_at', 'unknown'],
                'table' => 'climate_scan_jobs', 'key' => 'id', 'age' => 'updated_at', 'bytes' => [],
                'refs' => [['climate_scan_job_plots', 'job_id']], 'unknown' => true,
                'note' => 'Somente cabeçalhos dos jobs; resultados, achados e estado operacional não são inventariados integralmente.',
            ],
            [
                'spec' => ['weather_jobs', 'Jobs de monitoramento meteorológico', 'jobs_evidence', 'updated_at', 'unknown'],
                'table' => 'weather_monitor_jobs', 'key' => 'id', 'age' => 'updated_at', 'bytes' => [],
                'refs' => [
                    ['weather_monitor_job_plots', 'job_id'], ['weather_occurrence_alerts', 'job_id'],
                    ['weather_occurrence_cursors', 'job_id'],
                ], 'unknown' => true,
                'note' => 'Somente cabeçalhos dos jobs. Resultados, alertas e cursores com coluna job_id reconhecida contam como vínculos, mesmo sem FK. Revisão manual obrigatória para agendamentos, evidências copiadas e demais dependências não inventariadas.',
            ],
            [
                'spec' => ['queue_jobs', 'Fila de processamento', 'jobs_evidence', 'created_at', 'database_field_bytes'],
                'table' => 'jobs', 'key' => 'id', 'age' => 'created_at', 'epoch' => true,
                'bytes' => ['payload'], 'stateBlocked' => true, 'unknown' => true,
                'note' => 'Jobs enfileirados ou em execução são protegidos independentemente da idade.',
            ],
            [
                'spec' => ['failed_jobs', 'Falhas de processamento', 'jobs_evidence', 'failed_at', 'database_field_bytes'],
                'table' => 'failed_jobs', 'key' => 'id', 'age' => 'failed_at', 'bytes' => ['payload', 'exception'], 'unknown' => true,
                'note' => 'Falhas podem ser necessárias para auditoria ou reprocessamento. Payloads e erros privados não são retornados.',
            ],
        ];
    }

    private function source(array $source): array
    {
        $linked = (array) ($source['linked'] ?? []);
        $required = array_unique([
            $source['key'], $source['age'], ...$source['bytes'], ...$linked,
            ...array_filter([$source['size'] ?? null, $source['blockedIfNotNull'] ?? null]),
        ]);
        $availability = $this->availability($source['table'], $required);
        if ($availability !== null) {
            return $this->category($source['spec'], $availability);
        }
        $query = $this->query($source['table'], $source['key'], $source['age']);
        if (isset($source['size'])) {
            $query->addSelect('s.'.$source['size'].' as measured_bytes');
        } elseif ($source['bytes'] !== []) {
            $terms = array_map(fn (string $column): string => $this->byteLength($column), $source['bytes']);
            $query->selectRaw(implode(' + ', $terms).' AS measured_bytes');
        } else {
            $query->selectRaw('NULL AS measured_bytes');
        }
        [$references, $unknown] = $this->references($source['refs'] ?? [], $source['key']);
        foreach ($linked as $column) {
            $references .= ' OR s.'.$column.' IS NOT NULL';
        }
        $query->selectRaw("CASE WHEN ($references) THEN 1 ELSE 0 END AS referenced");
        if (isset($source['blockedIfNotNull'])) {
            $query->selectRaw('CASE WHEN s.'.$source['blockedIfNotNull'].' IS NOT NULL THEN 1 ELSE 0 END AS protected_state');
        }
        [$rows, $complete] = $this->rows($query, $source['key']);
        foreach ($rows as $row) {
            $row->dependency_unknown = $unknown || ($source['unknown'] ?? false);
            $row->state_blocked = ($source['stateBlocked'] ?? false) || (bool) ($row->protected_state ?? false);
        }

        return $this->category($source['spec'], 'available',
            $this->summarize($rows, $source['epoch'] ?? false), $complete, $source['note']);
    }

    private function query(string $table, string $key, string $age): Builder
    {
        $this->budget();

        return $this->db->table($table.' as s')
            ->selectRaw($this->hint().'s.'.$key.' AS row_id, s.'.$age.' AS age_at');
    }

    private function rows(Builder $query, string $key): array
    {
        $rows = $query->orderBy('s.'.$key)->limit($this->limit + 1)->get()->all();
        $this->budget();

        return [array_slice($rows, 0, $this->limit), count($rows) <= $this->limit];
    }

    private function references(array $references, string $key): array
    {
        $sql = ['0 = 1'];
        $unknown = false;
        foreach ($references as [$table, $column]) {
            $availability = $this->availability($table, [$column]);
            if ($availability === 'schema_unsupported') {
                $unknown = true;
            } elseif ($availability === null) {
                $sql[] = "EXISTS (SELECT 1 FROM $table AS dependency WHERE dependency.$column = s.$key LIMIT 1)";
            }
        }

        return [implode(' OR ', $sql), $unknown];
    }

    private function availability(string $table, array $required): ?string
    {
        $this->budget();
        if (! array_key_exists($table, $this->schema)) {
            if ($this->db->getDriverName() === 'mysql') {
                $rows = $this->db->select(
                    'SELECT '.$this->hint().'COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 128',
                    [$table],
                );
            } else {
                $rows = $this->db->select('SELECT name FROM pragma_table_info(?) LIMIT 128', [$table]);
            }
            $this->budget();
            if (count($rows) >= 128) {
                throw new RuntimeException('Limite de metadados da fonte excedido.');
            }
            $this->schema[$table] = array_map(fn (object $row): string => $row->name, $rows);
        }
        if ($this->schema[$table] === []) {
            return 'not_installed';
        }

        return array_diff($required, $this->schema[$table]) === [] ? null : 'schema_unsupported';
    }

    private function byteLength(string $column): string
    {
        $type = $this->db->getDriverName() === 'mysql' ? 'BINARY' : 'BLOB';

        return "COALESCE(LENGTH(CAST(s.$column AS $type)), 0)";
    }

    private function summarize(array $rows, bool $epoch = false): array
    {
        $counts = [
            'assessed' => 0, 'hypotheticalCandidates' => 0, 'policyBlockedCandidates' => 0,
            'referenceBlockedCandidates' => 0, 'stateBlockedCandidates' => 0, 'dependencyUnknownCandidates' => 0,
            'unknownAge' => 0, 'unknownSize' => 0, 'knownBytes' => 0, 'candidateKnownBytes' => 0,
            'oldestAt' => null, 'newestAt' => null,
        ];
        foreach ($rows as $row) {
            $this->budget();
            $counts['assessed']++;
            $bytes = $row->measured_bytes === null ? null : $this->integer($row->measured_bytes);
            if ($bytes === null) {
                $counts['unknownSize']++;
            } else {
                $counts['knownBytes'] = $this->sum($counts['knownBytes'], $bytes);
            }
            if ($row->age_at === null) {
                $counts['unknownAge']++;

                continue;
            }
            $at = $epoch ? CarbonImmutable::createFromTimestampUTC($this->integer($row->age_at))
                : CarbonImmutable::parse($row->age_at, 'UTC');
            $iso = $at->toISOString();
            $counts['oldestAt'] = $counts['oldestAt'] === null || $iso < $counts['oldestAt'] ? $iso : $counts['oldestAt'];
            $counts['newestAt'] = $counts['newestAt'] === null || $iso > $counts['newestAt'] ? $iso : $counts['newestAt'];
            if ($at->greaterThanOrEqualTo($this->cutoff)) {
                continue;
            }
            $counts['hypotheticalCandidates']++;
            $counts['policyBlockedCandidates']++;
            $counts['candidateKnownBytes'] = $this->sum($counts['candidateKnownBytes'], $bytes ?? 0);
            $counts['referenceBlockedCandidates'] += (int) (bool) $row->referenced;
            $counts['stateBlockedCandidates'] += (int) (bool) $row->state_blocked;
            $counts['dependencyUnknownCandidates'] += (int) (bool) $row->dependency_unknown;
        }

        return $counts;
    }

    private function blobs(array $spec, array $rows, bool $complete): array
    {
        $blobs = [];
        $root = null;
        try {
            foreach ($rows as $row) {
                $this->budget();
                if ($row->type === 'folder') {
                    continue;
                }
                $blob = (object) [
                    'age_at' => null, 'measured_bytes' => null, 'referenced' => true,
                    'state_blocked' => false, 'dependency_unknown' => true,
                ];
                if ($row->storage_path !== null) {
                    if (! preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $row->row_id)
                        || $row->storage_path !== 'user-files/'.$row->row_id) {
                        throw new RuntimeException('Caminho de blob não autorizado.');
                    }
                    $root ??= $this->localRoot();
                    $directory = $root.DIRECTORY_SEPARATOR.'user-files';
                    $this->stat($directory, 0040000);
                    $stat = $this->stat($directory.DIRECTORY_SEPARATOR.$row->row_id, 0100000);
                    $blob->age_at = $stat['mtime'];
                    $blob->measured_bytes = $stat['size'];
                }
                $blobs[] = $blob;
            }
        } catch (Throwable) {
            $this->budget();

            return $this->category($spec, 'error', message: 'Falha ao aferir metadados de blob: arquivo ausente, ilegível, link, caminho ou storage não autorizado. Tamanhos e contagens físicos não foram concluídos; nenhum caminho é divulgado.');
        }

        return $this->category($spec, 'available', $this->summarize($blobs, true), $complete,
            'Somente stat de arquivos vinculados na janela do cadastro, sem abrir conteúdo ou listar diretórios. Ausência de caminho cadastrado resulta em idade e tamanho desconhecidos. Todos os blobs têm vínculo com o cadastro; mtime não comprova último acesso.');
    }

    private function localRoot(): string
    {
        $root = config('filesystems.disks.local.root');
        if (config('filesystems.disks.local.driver') !== 'local' || ! is_string($root) || str_contains($root, "\0")) {
            throw new RuntimeException('Storage local não autorizado.');
        }
        $storage = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, storage_path()), DIRECTORY_SEPARATOR);
        $root = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $root), DIRECTORY_SEPARATOR);
        $prefix = $storage.DIRECTORY_SEPARATOR;
        $matches = DIRECTORY_SEPARATOR === '\\' ? str_starts_with(strtolower($root), strtolower($prefix)) : str_starts_with($root, $prefix);
        if (! $matches) {
            throw new RuntimeException('Storage fora da raiz autorizada.');
        }
        $this->stat($storage, 0040000);
        $path = $storage;
        foreach (explode(DIRECTORY_SEPARATOR, substr($root, strlen($prefix))) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new RuntimeException('Storage fora da raiz autorizada.');
            }
            $path .= DIRECTORY_SEPARATOR.$part;
            $this->stat($path, 0040000);
        }

        return $root;
    }

    private function stat(string $path, int $expectedType): array
    {
        $this->budget();
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || is_link($path) || ($stat['mode'] & 0170000) !== $expectedType) {
            throw new RuntimeException('Metadados de arquivo indisponíveis.');
        }

        return $stat;
    }

    private function category(array $spec, string $status, ?array $counts = null, bool $complete = false, ?string $message = null): array
    {
        return [
            'id' => $spec[0], 'label' => $spec[1], 'group' => $spec[2], 'ageBasis' => $spec[3], 'byteBasis' => $spec[4],
            'status' => $status, 'complete' => $complete, 'counts' => $counts,
            'message' => $message ?? match ($status) {
                'not_installed' => 'Fonte não instalada neste banco; contagem e tamanho desconhecidos, não zero.',
                'schema_unsupported' => 'Schema desta fonte não reconhecido; contagem e tamanho não foram aferidos.',
                default => 'Não foi possível concluir a leitura desta fonte.',
            },
        ];
    }

    private function integer(mixed $value): int
    {
        if ((! is_int($value) && (! is_string($value) || ! preg_match('/^\d+$/D', $value)))
            || (float) $value < 0 || (float) $value > 9007199254740991) {
            throw new RuntimeException('Metadado numérico fora dos limites.');
        }

        return (int) $value;
    }

    private function sum(int $left, int $right): int
    {
        return $this->integer($left + $right);
    }

    private function hint(): string
    {
        return $this->db->getDriverName() === 'mysql' ? '/*+ MAX_EXECUTION_TIME('.self::MAX_QUERY_MS.') */ ' : '';
    }

    private function budget(): void
    {
        if ((hrtime(true) - $this->startedAt) / 1000000 >= self::MAX_DURATION_MS) {
            throw new RuntimeException('Limite de duração da prévia atingido.');
        }
    }
}
