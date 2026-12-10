<?php

namespace App\Services\Proagro;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Normalizer;
use RuntimeException;
use stdClass;

class PlotCrops
{
    private const HISTORY_LIMIT = 20;

    private const OPTIONS = [
        ['value' => 'ALGODAO', 'label' => 'Algodão'],
        ['value' => 'ALHO', 'label' => 'Alho'],
        ['value' => 'AMENDOIM', 'label' => 'Amendoim'],
        ['value' => 'ARROZ', 'label' => 'Arroz'],
        ['value' => 'AVEIA', 'label' => 'Aveia'],
        ['value' => 'BATATA', 'label' => 'Batata'],
        ['value' => 'CAFE', 'label' => 'Café'],
        ['value' => 'CANA-DE-ACUCAR', 'label' => 'Cana-de-açúcar'],
        ['value' => 'CANOLA', 'label' => 'Canola'],
        ['value' => 'CEBOLA', 'label' => 'Cebola'],
        ['value' => 'CENTEIO', 'label' => 'Centeio'],
        ['value' => 'CEVADA', 'label' => 'Cevada'],
        ['value' => 'FEIJAO', 'label' => 'Feijão'],
        ['value' => 'FUMO', 'label' => 'Fumo'],
        ['value' => 'GIRASSOL', 'label' => 'Girassol'],
        ['value' => 'MACA', 'label' => 'Maçã'],
        ['value' => 'MANDIOCA', 'label' => 'Mandioca'],
        ['value' => 'MILHO', 'label' => 'Milho'],
        ['value' => 'SOJA', 'label' => 'Soja'],
        ['value' => 'SORGO', 'label' => 'Sorgo'],
        ['value' => 'TOMATE', 'label' => 'Tomate'],
        ['value' => 'TRIGO', 'label' => 'Trigo'],
        ['value' => 'TRITICALE', 'label' => 'Triticale'],
        ['value' => 'UVA', 'label' => 'Uva'],
    ];

    public function __construct(private PortfolioAccess $access) {}

    /**
     * @return array{change: array{plotId: string, crop: string, startedOn: string, reason: string}}|array{message: string, field: string}
     */
    public function validateChange(mixed $input): array
    {
        if (! $input instanceof stdClass) {
            return ['message' => 'Informe os dados da alteração em um objeto JSON.', 'field' => 'plotId'];
        }
        $plotId = is_string($input->plotId ?? null) ? trim($input->plotId) : '';
        if (! Str::isUuid($plotId)) {
            return ['message' => 'Identificador de gleba inválido.', 'field' => 'plotId'];
        }

        $crop = $this->normalizeCrop(is_string($input->crop ?? null) ? $input->crop : '');
        if (! preg_match('/\A[A-Z0-9][A-Z0-9 .\/-]{1,39}\z/', $crop)
            || ! preg_match('/[A-Z].*[A-Z]/', $crop)) {
            return [
                'message' => 'Informe uma cultura válida: de 2 a 40 caracteres, com letras, números, espaço, hífen, barra ou ponto.',
                'field' => 'crop',
            ];
        }

        $startedOn = is_string($input->startedOn ?? null) ? trim($input->startedOn) : '';
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $startedOn, $date)
            || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            || $startedOn < '2000-01-01' || $startedOn > now('UTC')->addDay()->toDateString()) {
            return ['message' => 'Informe uma data de início válida, entre 01/01/2000 e hoje.', 'field' => 'startedOn'];
        }

        $reason = is_string($input->reason ?? null) ? $input->reason : '';
        $reason = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $reason);
        $reason = $this->trimText(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $reason)
            ?? throw new RuntimeException('Não foi possível normalizar o motivo.'));
        $reasonLength = strlen(mb_convert_encoding($reason, 'UTF-16LE', 'UTF-8')) / 2;
        if ($reasonLength < 3 || $reasonLength > 500) {
            return ['message' => 'Informe o motivo da alteração, com 3 a 500 caracteres.', 'field' => 'reason'];
        }

        return ['change' => [
            'plotId' => strtolower($plotId),
            'crop' => $crop,
            'startedOn' => $startedOn,
            'reason' => $reason,
        ]];
    }

    public function payload(User $user, string $operationId): array
    {
        $operation = DB::table('proagro_operations')->where('id', $operationId)
            ->where('imported_by', $user->getKey())->first(['id', 'cultura']);
        abort_if($operation === null, 404, 'Operação não encontrada para este perfil.');

        $plots = DB::table('proagro_plots')->where('operation_id', $operation->id)
            ->orderBy('num_gleba')->orderBy('id')->get(['id', 'num_gleba']);
        $ranked = DB::table('proagro_plot_crops')
            ->where('operation_id', $operation->id)
            ->select([
                'id', 'plot_id', 'operation_id', 'financed_crop', 'previous_crop', 'crop',
                'started_on', 'reason', 'changed_by_name', 'created_at',
            ])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY plot_id ORDER BY seq DESC) AS history_rank');
        $rows = DB::query()->fromSub($ranked, 'crop_history')
            ->where('history_rank', '<=', self::HISTORY_LIMIT + 1)
            ->orderBy('plot_id')->orderBy('history_rank')->get();
        $history = [];
        foreach ($rows as $row) {
            $history[$row->plot_id][] = $this->serializeEntry($row);
        }

        $financed = $this->nullableText($operation->cultura);
        $result = [];
        foreach ($plots as $plot) {
            $entries = $history[$plot->id] ?? [];
            $latest = $entries[0] ?? null;
            $result[] = [
                'plotId' => $plot->id,
                'operationId' => $operation->id,
                'plotNumber' => $plot->num_gleba,
                'financedCrop' => $financed,
                'currentCrop' => $latest['crop'] ?? null,
                'effectiveCrop' => $latest['crop'] ?? $financed,
                'currentSince' => $latest['startedOn'] ?? null,
                'changedAt' => $latest['changedAt'] ?? null,
                'changedByName' => $latest['changedByName'] ?? null,
                'reason' => $latest['reason'] ?? null,
                'history' => array_slice($entries, 0, self::HISTORY_LIMIT),
                'historyHasMore' => count($entries) > self::HISTORY_LIMIT,
                'vigorSignal' => null,
            ];
        }

        return [
            'operationId' => $operation->id,
            'financedCrop' => $financed,
            'cropOptions' => self::OPTIONS,
            'plots' => $result,
        ];
    }

    /**
     * @param  list<string>  $operationIds
     * @return array<string, list<array{plotId: string, plotNumber: string, crop: string, startedOn: string}>>
     */
    public function currentForOperations(array $operationIds): array
    {
        $result = [];
        foreach (array_chunk($operationIds, 200) as $ids) {
            $latest = DB::table('proagro_plot_crops')->whereIn('operation_id', $ids)
                ->select('plot_id')->selectRaw('MAX(seq) AS latest_seq')->groupBy('plot_id');
            $rows = DB::table('proagro_plot_crops as crop')
                ->joinSub($latest, 'latest', fn (JoinClause $join) => $join->on('crop.seq', '=', 'latest.latest_seq'))
                ->join('proagro_plots as plot', function (JoinClause $join): void {
                    $join->on('plot.id', '=', 'crop.plot_id')->on('plot.operation_id', '=', 'crop.operation_id');
                })
                ->orderBy('plot.operation_id')->orderBy('plot.num_gleba')->orderBy('plot.id')
                ->get(['plot.operation_id', 'plot.id', 'plot.num_gleba', 'crop.crop', 'crop.started_on']);
            foreach ($rows as $row) {
                $result[$row->operation_id][] = [
                    'plotId' => $row->id,
                    'plotNumber' => $row->num_gleba,
                    'crop' => $row->crop,
                    'startedOn' => $row->started_on,
                ];
            }
        }

        return $result;
    }

    public function effectiveOn(string $plotId, string $date, ?string $financedCrop): array
    {
        $row = DB::table('proagro_plot_crops')->where('plot_id', $plotId)->where('started_on', '<=', $date)->orderByDesc('seq')->first();

        return ['crop' => $row?->crop ?? $this->nullableText($financedCrop), 'startedOn' => $row?->started_on, 'declared' => $row !== null];
    }

    /** @param  array{plotId: string, crop: string, startedOn: string, reason: string}  $change */
    public function record(User $user, array $change): array
    {
        return DB::transaction(function () use ($user, $change): array {
            $owner = $this->access->lockImporter($user);
            $plot = DB::table('proagro_plots as plot')
                ->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
                ->where('plot.id', $change['plotId'])->where('operation.imported_by', $owner->getKey())
                ->first([
                    'plot.id', 'plot.operation_id', 'plot.num_gleba',
                    'operation.cultura', 'operation.ref_bacen',
                ]);
            abort_if($plot === null, 404, 'Gleba não encontrada para este perfil.');

            $last = DB::table('proagro_plot_crops')->where('plot_id', $plot->id)
                ->where('operation_id', $plot->operation_id)->orderByDesc('seq')->first();
            if ($last !== null && (string) $last->changed_by === (string) $owner->getKey()
                && $last->crop === $change['crop'] && $last->started_on === $change['startedOn']
                && $last->reason === $change['reason']) {
                return [
                    'status' => 'replayed',
                    'entry' => $this->serializeEntry($last),
                    ...$this->payload($owner, $plot->operation_id),
                ];
            }
            $financed = $this->nullableText($plot->cultura);
            $previous = $last->crop ?? $financed;
            if ($this->normalizeCrop($previous ?? '') === $change['crop']
                && ($last === null || $last->started_on === $change['startedOn'])) {
                return ['status' => 'unchanged'];
            }

            $author = $this->trimText(mb_substr($this->trimText((string) $owner->name), 0, 200));
            $entry = [
                'id' => (string) Str::uuid(),
                'plot_id' => $plot->id,
                'operation_id' => $plot->operation_id,
                'ref_bacen' => $this->nullableText($plot->ref_bacen),
                'plot_number' => $this->nullableText($plot->num_gleba),
                'financed_crop' => $financed,
                'previous_crop' => $previous,
                'crop' => $change['crop'],
                'started_on' => $change['startedOn'],
                'reason' => $change['reason'],
                'changed_by' => $owner->getKey(),
                'changed_by_name' => $author !== '' ? $author : 'Usuário',
                'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ];
            DB::table('proagro_plot_crops')->insert($entry);

            return [
                'status' => 'saved',
                'entry' => $this->serializeEntry((object) $entry),
                ...$this->payload($owner, $plot->operation_id),
            ];
        }, attempts: 3);
    }

    private function normalizeCrop(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_D);
        if ($normalized === false) {
            throw new RuntimeException('Não foi possível normalizar a cultura.');
        }
        $withoutAccents = preg_replace('/[\x{0300}-\x{036f}]/u', '', $normalized)
            ?? throw new RuntimeException('Não foi possível normalizar a cultura.');
        $spaces = preg_replace('/\s+/u', ' ', $withoutAccents)
            ?? throw new RuntimeException('Não foi possível normalizar a cultura.');

        return mb_strtoupper($this->trimText($spaces));
    }

    private function trimText(string $value): string
    {
        return preg_replace('/\A[\s\x{FEFF}]+|[\s\x{FEFF}]+\z/u', '', $value)
            ?? throw new RuntimeException('Não foi possível normalizar o texto.');
    }

    private function nullableText(?string $value): ?string
    {
        $text = $this->trimText($value ?? '');

        return $text === '' ? null : $text;
    }

    private function serializeEntry(stdClass $entry): array
    {
        return [
            'id' => $entry->id,
            'plotId' => $entry->plot_id,
            'operationId' => $entry->operation_id,
            'financedCrop' => $entry->financed_crop,
            'previousCrop' => $entry->previous_crop,
            'crop' => $entry->crop,
            'startedOn' => $entry->started_on,
            'reason' => $entry->reason,
            'changedByName' => $entry->changed_by_name,
            'changedAt' => CarbonImmutable::parse($entry->created_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}
