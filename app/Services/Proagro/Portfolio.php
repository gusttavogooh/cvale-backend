<?php

namespace App\Services\Proagro;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Normalizer;
use RuntimeException;
use stdClass;

class Portfolio
{
    public function __construct(
        private Geometry $geometry,
        private PlotCrops $plotCrops,
        private PortfolioAccess $access,
    ) {}

    public function listing(User $user, array $filters): array
    {
        $query = DB::table('proagro_operations')->where('imported_by', $user->getKey());
        foreach (['uf', 'cultura', 'cooperativa' => 'cooperativa_nome', 'status', 'id'] as $parameter => $column) {
            if (is_int($parameter)) {
                $parameter = $column;
            }
            if (isset($filters[$parameter]) && $filters[$parameter] !== '') {
                $query->where($column, $filters[$parameter]);
            }
        }

        $search = trim((string) ($filters['q'] ?? $filters['refBacen'] ?? ''));
        if ($search !== '') {
            $this->applySearch($query, $search, [
                'ref_bacen', 'associado_nome', 'cooperativa_nome', 'cidade', 'cultura', 'id_operacao_origem',
            ]);
        }

        $query->orderByRaw('CASE WHEN data_vencimento IS NULL THEN 1 ELSE 0 END')
            ->orderBy('data_vencimento')->orderByDesc('created_at')->orderBy('id');
        if (($filters['picker'] ?? null) === 'true') {
            $requestedLimit = filter_var($filters['limit'] ?? 50, FILTER_VALIDATE_INT);
            $query->limit($requestedLimit === false ? 50 : min(max($requestedLimit, 1), 100));
        }
        $operations = $query->get();
        $includeGeometry = ($filters['geometry'] ?? null) === 'true';
        $plotsByOperation = [];
        foreach (array_chunk($operations->pluck('id')->all(), 200) as $ids) {
            $columns = ['id', 'operation_id', 'num_gleba'];
            if ($includeGeometry) {
                $columns[] = 'geometry_wkt';
            }
            $plots = DB::table('proagro_plots')->whereIn('operation_id', $ids)
                ->orderBy('operation_id')->orderBy('num_gleba')->orderBy('id')->get($columns);
            foreach ($plots as $plot) {
                $plotsByOperation[$plot->operation_id][] = $plot;
            }
        }
        $currentCrops = $this->plotCrops->currentForOperations($operations->pluck('id')->all());

        $result = [];
        $associates = [];
        $kpis = [
            'operations' => 0, 'associates' => 0, 'contractedValue' => 0.0, 'financedArea' => 0.0,
            'dueSoon' => 0, 'identityPending' => 0, 'contractedValueMissing' => 0,
        ];
        $today = now('UTC')->toDateString();
        $dueLimit = now('UTC')->addDays(30)->toDateString();
        foreach ($operations as $operation) {
            $item = $this->serializeOperation($operation);
            $item['glebas'] = [];
            $item['gleba_culturas_atuais'] = $currentCrops[$operation->id] ?? [];
            if ($includeGeometry) {
                $item['gleba_geometries'] = [];
            }
            foreach ($plotsByOperation[$operation->id] ?? [] as $plot) {
                $item['glebas'][] = $plot->num_gleba;
                if ($includeGeometry) {
                    $item['gleba_geometries'][] = $this->serializePlotGeometry($plot);
                }
            }
            $result[] = $item;
            $kpis['operations']++;
            $kpis['contractedValue'] += $item['valor_contratado'] ?? 0;
            $kpis['financedArea'] += $item['area_financiada'];
            if ($item['cpf_cnpj'] !== null && $item['cpf_cnpj'] !== '') {
                $associates[$item['cpf_cnpj']] = true;
            }
            if (! $item['ref_bacen'] || ! $item['associado_nome'] || ! $item['cpf_cnpj']) {
                $kpis['identityPending']++;
            }
            if ($item['valor_contratado'] === null) {
                $kpis['contractedValueMissing']++;
            }
            if ($item['data_vencimento'] !== null && $item['data_vencimento'] >= $today
                && $item['data_vencimento'] <= $dueLimit) {
                $kpis['dueSoon']++;
            }
        }
        $kpis['associates'] = count($associates);

        return [
            'role' => $user->role,
            'category' => 'cvale_proagro',
            'kpis' => $kpis,
            'pendingImportAvailable' => true,
            'operations' => $result,
        ];
    }

    public function geometry(User $user, string $operationId): array
    {
        $exists = DB::table('proagro_operations')->where('id', $operationId)
            ->where('imported_by', $user->getKey())->exists();
        abort_unless($exists, 404, 'Operação não encontrada para este perfil.');

        $plots = DB::table('proagro_plots')->where('operation_id', $operationId)
            ->orderBy('num_gleba')->orderBy('id')->get(['id', 'num_gleba', 'geometry_wkt']);

        return [
            'operationId' => $operationId,
            'plots' => $plots->map(fn (stdClass $plot): array => $this->serializePlotGeometry($plot))->all(),
        ];
    }

    public function map(User $user, array $filters): array
    {
        $operationId = isset($filters['operationId']) ? strtolower($filters['operationId']) : null;
        if ($operationId !== null) {
            $exists = DB::table('proagro_operations')->where('id', $operationId)
                ->where('imported_by', $user->getKey())->exists();
            abort_unless($exists, 404, 'Operação não encontrada para este perfil.');
        }

        $limit = (int) ($filters['limit'] ?? 250);
        $query = DB::table('proagro_plots as plots')
            ->join('proagro_operations as operations', 'operations.id', '=', 'plots.operation_id')
            ->where('operations.imported_by', $user->getKey());
        if ($operationId !== null) {
            $query->where('plots.operation_id', $operationId);
        }
        if (isset($filters['cursor'])) {
            $query->where('plots.id', '>', strtolower($filters['cursor']));
        }
        $plots = $query->orderBy('plots.id')->limit($limit + 1)
            ->get(['plots.id', 'plots.operation_id', 'plots.num_gleba', 'plots.geometry_wkt']);
        $nextCursor = $plots->count() > $limit ? $plots[$limit - 1]->id : null;

        return [
            'plots' => $plots->take($limit)->map(fn (stdClass $plot): array => [
                ...$this->serializePlotGeometry($plot),
                'operationId' => $plot->operation_id,
            ])->values()->all(),
            'nextCursor' => $nextCursor,
        ];
    }

    public function search(User $user, string $input, int $limit): array
    {
        $search = trim(preg_replace('/\p{Cc}/u', ' ', $input)
            ?? throw new RuntimeException('Não foi possível normalizar a pesquisa.'));
        $digits = preg_replace('/\D+/', '', $search);
        $length = strlen(mb_convert_encoding($search, 'UTF-16LE', 'UTF-8')) / 2;
        if ($search === '' || $length > 100 || ($length < 3 && strlen($digits) < 3)) {
            return ['items' => []];
        }

        $query = DB::table('proagro_operations')->where('imported_by', $user->getKey());
        $this->applySearch($query, $search, [
            'ref_bacen', 'associado_nome', 'cooperativa_nome', 'id_operacao_origem',
        ], includeUnaccented: true);
        $operations = $query->orderByRaw('CASE WHEN associado_nome IS NULL THEN 1 ELSE 0 END')
            ->orderBy('associado_nome')->orderBy('ref_bacen')->orderBy('id')->limit($limit)
            ->get([
                'id', 'ref_bacen', 'associado_nome', 'cpf_cnpj', 'id_operacao_origem',
                'status', 'cultura', 'cidade', 'uf', 'cooperativa_nome', 'data_vencimento',
            ]);
        $plotsByOperation = [];
        if ($operations->isNotEmpty()) {
            $plots = DB::table('proagro_plots')->whereIn('operation_id', $operations->pluck('id'))
                ->orderBy('num_gleba')->orderBy('id')->get(['operation_id', 'num_gleba']);
            foreach ($plots as $plot) {
                $plotsByOperation[$plot->operation_id][] = $plot->num_gleba;
            }
        }

        return ['items' => $operations->map(function (stdClass $operation) use ($plotsByOperation): array {
            $document = preg_replace('/\D+/', '', $operation->cpf_cnpj ?? '');

            return [
                'operationId' => $operation->id,
                'associateName' => $operation->associado_nome ?: 'Identificação pendente',
                'documentMasked' => $this->maskDocument($document),
                'documentType' => ! $operation->cpf_cnpj ? null : (strlen($document) === 14 ? 'cnpj' : 'cpf'),
                'refBacen' => $operation->ref_bacen,
                'sourceOperationId' => $operation->id_operacao_origem ?: null,
                'category' => 'cvale_proagro',
                'status' => $operation->status,
                'crop' => $operation->cultura,
                'plotNumbers' => $plotsByOperation[$operation->id] ?? [],
                'city' => $operation->cidade,
                'state' => $operation->uf,
                'cooperativeName' => $operation->cooperativa_nome,
                'dueDate' => $operation->data_vencimento,
            ];
        })->all()];
    }

    public function preview(User $user, array $spreadsheet): array
    {
        return DB::transaction(fn (): array => $this->analyze($this->access->lockImporter($user), $spreadsheet)['preview']);
    }

    public function import(User $user, array $spreadsheet): array
    {
        return DB::transaction(function () use ($user, $spreadsheet): array {
            $owner = $this->access->lockImporter($user);
            $analysis = $this->analyze($owner, $spreadsheet);
            if (! $analysis['preview']['valid']) {
                return ['preview' => $analysis['preview']];
            }

            $now = now();
            $operationRows = [];
            $operationIds = [];
            foreach ($analysis['operations'] as $key => $operation) {
                $id = $operation['existing_id'] ?? (string) Str::uuid();
                $operationIds[$key] = $id;
                unset($operation['existing_id'], $operation['source_row']);
                $operation['dados_origem'] = $operation['dados_origem'] === null
                    ? null : json_encode($operation['dados_origem'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $operationRows[] = [
                    'id' => $id,
                    'imported_by' => $owner->getKey(),
                    ...$operation,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $operationUpdates = [
                'workspace_id', 'categoria', 'ref_bacen', 'central', 'cooperativa_codigo', 'cooperativa_nome',
                'associado_nome', 'cpf_cnpj', 'cpf_cnpj_normalizado', 'cultura', 'cidade', 'uf',
                'valor_contratado', 'area_financiada', 'data_inicio_plantio', 'data_final_plantio',
                'data_vencimento', 'ciclo_cultivar', 'origem_registro', 'id_operacao_origem',
                'valor_liberado', 'dados_origem', 'updated_at',
            ];
            foreach (array_chunk($operationRows, 25) as $chunk) {
                DB::table('proagro_operations')->upsert($chunk, ['id'], $operationUpdates);
            }

            $existingPlots = [];
            foreach (array_chunk(array_values($operationIds), 200) as $ids) {
                $plots = DB::table('proagro_plots')->whereIn('operation_id', $ids)
                    ->get(['id', 'operation_id', 'num_gleba', 'registros_origem']);
                foreach ($plots as $plot) {
                    $existingPlots[$plot->operation_id][$plot->num_gleba] = $plot;
                }
            }
            $plotRows = [];
            foreach ($spreadsheet['plots'] as $key => $plots) {
                $operationId = $operationIds[$key];
                foreach ($plots as $number => $plot) {
                    $existing = $existingPlots[$operationId][$number] ?? null;
                    $source = $plot['registros_origem'] ?? $existing?->registros_origem;
                    $plotRows[] = [
                        'id' => $existing?->id ?? (string) Str::uuid(),
                        'operation_id' => $operationId,
                        'num_gleba' => (string) $number,
                        'geometry_wkt' => $plot['geometry_wkt'],
                        'registros_origem' => $source,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($plotRows, 100) as $chunk) {
                DB::table('proagro_plots')->upsert($chunk, ['id'], ['geometry_wkt', 'registros_origem', 'updated_at']);
            }

            return [
                'message' => 'Planilha importada com sucesso.',
                'operations' => count($operationRows),
                'plots' => count($plotRows),
                'ignoredRows' => $spreadsheet['ignoredRows'],
                'identityPending' => $analysis['preview']['identityPending'],
            ];
        });
    }

    public function updateStatus(User $user, string $id, string $status): array
    {
        return DB::transaction(function () use ($user, $id, $status): array {
            $owner = $this->access->lockImporter($user);
            $query = DB::table('proagro_operations')->where('imported_by', $owner->getKey())->where('id', $id);
            $operation = $query->first();
            abort_if($operation === null, 404, 'Operação não encontrada.');
            $query->update(['status' => $status, 'updated_at' => now()]);
            $operation->status = $status;

            return $this->serializeOperation($operation);
        });
    }

    public function delete(User $user, array $ids, bool $all): void
    {
        DB::transaction(function () use ($user, $ids, $all): void {
            $owner = $this->access->lockImporter($user);
            if ($all) {
                DB::table('proagro_operations')->where('imported_by', $owner->getKey())->delete();

                return;
            }
            foreach (array_chunk($ids, 200) as $chunk) {
                DB::table('proagro_operations')->where('imported_by', $owner->getKey())
                    ->whereIn('id', $chunk)->delete();
            }
        });
    }

    private function analyze(User $user, array $spreadsheet): array
    {
        $existing = DB::table('proagro_operations')->where('imported_by', $user->getKey())->get();
        $byReference = [];
        $byOrigin = [];
        foreach ($existing as $operation) {
            if ($operation->ref_bacen !== null && $operation->ref_bacen !== '') {
                $byReference[$operation->ref_bacen][] = $operation;
            }
            if ($operation->origem_registro === 'risco_clim' && $operation->id_operacao_origem) {
                $byOrigin[$operation->id_operacao_origem] = $operation;
            }
        }

        $operations = [];
        $errors = $spreadsheet['errors'];
        $updates = 0;
        $targets = [];
        foreach ($spreadsheet['operations'] as $key => $operation) {
            $matches = $operation['origem_registro'] === 'risco_clim'
                ? (isset($byOrigin[$operation['id_operacao_origem']]) ? [$byOrigin[$operation['id_operacao_origem']]] : [])
                : ($byReference[$operation['ref_bacen']] ?? []);
            if (count($matches) > 1) {
                $errors[] = $this->issue($operation['source_row'], 'ref_bacen', 'Há mais de uma operação cadastrada para esta referência Bacen.', 'Resolva o conflito das operações existentes antes de importar.');
            }
            $match = $matches[0] ?? null;
            if ($match !== null && $operation['origem_registro'] !== 'risco_clim'
                && preg_replace('/\D+/', '', $match->cpf_cnpj ?? '') !== ($operation['cpf_cnpj_normalizado'] ?? '')) {
                $errors[] = $this->issue($operation['source_row'], 'cpf_cnpj', 'O CPF/CNPJ informado não corresponde à operação já cadastrada para esta referência Bacen.', 'Confira o CPF/CNPJ e a referência antes de atualizar a operação.');
            }
            if ($match !== null && isset($targets[$match->id])) {
                $errors[] = $this->issue($operation['source_row'], 'ref_bacen', 'Duas linhas da planilha apontam para a mesma operação cadastrada.', 'Concilie as origens antes de importar.');
            }
            if ($match !== null) {
                $targets[$match->id] = true;
                $updates++;
                if ($operation['origem_registro'] === 'risco_clim') {
                    foreach (['ref_bacen', 'associado_nome', 'cpf_cnpj', 'cpf_cnpj_normalizado', 'valor_contratado'] as $field) {
                        $operation[$field] = $match->{$field};
                    }
                } elseif ($match->origem_registro === 'risco_clim') {
                    foreach (['origem_registro', 'id_operacao_origem', 'valor_liberado'] as $field) {
                        $operation[$field] = $match->{$field};
                    }
                    $operation['dados_origem'] = $match->dados_origem === null
                        ? null : json_decode($match->dados_origem, true, 512, JSON_THROW_ON_ERROR);
                }
            }
            $operation['existing_id'] = $match?->id;
            $operation['workspace_id'] = $match !== null ? $match->workspace_id : ($user->owner_id ?? $user->getKey());
            $operation['categoria'] = $match !== null ? $match->categoria : 'cvale_proagro';
            $operations[$key] = $operation;
        }

        $errorRows = array_unique(array_column($errors, 'row'));
        $identityPending = count(array_filter($operations, static fn (array $operation): bool => (
            ! $operation['ref_bacen'] || ! $operation['associado_nome'] || ! $operation['cpf_cnpj']
        )));
        $total = count($operations);
        $preview = [
            'valid' => $total > 0 && $errors === [],
            'rows' => $spreadsheet['rows'],
            'acceptedRows' => max(0, $spreadsheet['rows'] - count($errorRows) - $spreadsheet['ignoredRows']),
            'ignoredRows' => $spreadsheet['ignoredRows'],
            'operations' => ['total' => $total, 'new' => $total - $updates, 'updates' => $updates],
            'identityPending' => $identityPending,
            'plots' => array_sum(array_map('count', $spreadsheet['plots'])),
            'errors' => $errors,
            'warnings' => $spreadsheet['warnings'],
        ];

        return ['preview' => $preview, 'operations' => $operations];
    }

    private function serializeOperation(stdClass $operation): array
    {
        return [
            'id' => $operation->id,
            'workspace_id' => $operation->workspace_id === null ? null : (string) $operation->workspace_id,
            'imported_by' => (string) $operation->imported_by,
            'ref_bacen' => $operation->ref_bacen,
            'categoria' => 'cvale_proagro',
            'central' => $operation->central,
            'cooperativa_codigo' => $operation->cooperativa_codigo,
            'cooperativa_nome' => $operation->cooperativa_nome,
            'associado_nome' => $operation->associado_nome,
            'cpf_cnpj' => $operation->cpf_cnpj,
            'cultura' => $operation->cultura,
            'cidade' => $operation->cidade,
            'uf' => $operation->uf,
            'valor_contratado' => $operation->valor_contratado === null ? null : (float) $operation->valor_contratado,
            'area_financiada' => (float) $operation->area_financiada,
            'data_inicio_plantio' => $operation->data_inicio_plantio,
            'data_final_plantio' => $operation->data_final_plantio,
            'data_vencimento' => $operation->data_vencimento,
            'ciclo_cultivar' => $operation->ciclo_cultivar,
            'status' => $operation->status,
            'origem_registro' => $operation->origem_registro,
            'id_operacao_origem' => $operation->id_operacao_origem,
            'valor_liberado' => $operation->valor_liberado === null ? null : (float) $operation->valor_liberado,
            'dados_origem' => $operation->dados_origem === null
                ? null : json_decode($operation->dados_origem, true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    private function serializePlotGeometry(stdClass $plot): array
    {
        $geometry = $this->geometry->parse($plot->geometry_wkt);
        if ($geometry === null) {
            throw new RuntimeException('Uma geometria armazenada na carteira é inválida.');
        }

        return [
            'plotId' => $plot->id,
            'plotNumber' => $plot->num_gleba,
            'geometry' => $geometry,
        ];
    }

    /** @param  list<string>  $columns */
    private function applySearch(Builder $query, string $search, array $columns, bool $includeUnaccented = false): void
    {
        $digits = preg_replace('/\D+/', '', $search);
        $withoutAccents = $search;
        if ($includeUnaccented) {
            $normalized = Normalizer::normalize($search, Normalizer::FORM_D);
            if ($normalized === false) {
                throw new RuntimeException('Não foi possível normalizar a pesquisa.');
            }
            $withoutAccents = preg_replace('/[\x{0300}-\x{036f}]/u', '', $normalized)
                ?? throw new RuntimeException('Não foi possível normalizar a pesquisa.');
        }
        $pattern = $this->searchPattern($search);
        $unaccentedPattern = $this->searchPattern($withoutAccents);
        $query->where(function (Builder $matches) use ($columns, $search, $withoutAccents, $pattern, $unaccentedPattern, $digits): void {
            foreach ($columns as $column) {
                $matches->orWhereRaw($column." LIKE ? ESCAPE '!'", [$pattern]);
                if ($withoutAccents !== $search && in_array($column, ['associado_nome', 'cooperativa_nome'], true)) {
                    $matches->orWhereRaw($column." LIKE ? ESCAPE '!'", [$unaccentedPattern]);
                }
            }
            if (strlen($digits) >= 3) {
                $matches->orWhereRaw("cpf_cnpj LIKE ? ESCAPE '!'", [$pattern]);
                if (in_array(strlen($digits), [11, 14], true)) {
                    $matches->orWhere('cpf_cnpj_normalizado', $digits);
                } else {
                    $matches->orWhere('cpf_cnpj_normalizado', 'like', '%'.$digits.'%');
                }
            }
        });
    }

    private function searchPattern(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%';
    }

    public function maskDocument(string $digits): string
    {
        return match (strlen($digits)) {
            0 => 'Não informado',
            11 => substr($digits, 0, 3).'.***.***-'.substr($digits, -2),
            14 => '**.***.***/****-'.substr($digits, -2),
            default => strlen($digits) <= 4 ? '***'.$digits : substr($digits, 0, 2).'***'.substr($digits, -2),
        };
    }

    private function issue(int $row, string $field, string $message, string $suggestion): array
    {
        return compact('row', 'field', 'message', 'suggestion');
    }
}
