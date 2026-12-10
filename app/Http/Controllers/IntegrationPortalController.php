<?php

namespace App\Http\Controllers;

use App\Models\IntegrationApiLog;
use App\Models\IntegrationCredential;
use App\Models\IntegrationWebhook;
use App\Models\IntegrationWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class IntegrationPortalController extends Controller
{
    public const LIMIT_30D = 10000;

    public function overview(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $since30d = now()->startOfDay()->subDays(29);
        $summary = $this->summary($userId, $since30d);

        return response()->json([
            'environment' => 'sandbox',
            'activeCredentials' => IntegrationCredential::query()->where('user_id', $userId)->whereNull('revoked_at')->count(),
            'activeWorkflows' => IntegrationWorkflow::query()->where('user_id', $userId)->where('active', true)->count(),
            'activeWebhooks' => IntegrationWebhook::query()->where('user_id', $userId)->where('active', true)->count(),
            'requests24h' => IntegrationApiLog::query()->where('user_id', $userId)->where('created_at', '>=', now()->subDay())->count(),
            'requests30d' => $summary['total'],
            'successRate' => $summary['total'] ? round($summary['successful'] * 100 / $summary['total'], 2) : 0.0,
        ]);
    }

    public function logs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'integer', 'between:100,599'],
            'method' => ['sometimes', Rule::in(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])],
            'path' => ['sometimes', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'perPage' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $query = IntegrationApiLog::query()->with('credential:id,name')
            ->where('user_id', $request->user()->id);
        $query->when(isset($data['status']), fn (Builder $q) => $q->where('status', $data['status']));
        $query->when(isset($data['method']), fn (Builder $q) => $q->where('method', $data['method']));
        $query->when(isset($data['path']), fn (Builder $q) => $q->where('path', 'like', '%'.$data['path'].'%'));
        $page = $query->latest('created_at')->latest('id')->paginate($data['perPage'] ?? 25);

        return response()->json([
            'logs' => collect($page->items())->map(fn (IntegrationApiLog $log): array => [
                'id' => $log->id,
                'credentialId' => $log->credential_id,
                'method' => $log->method,
                'path' => $log->path,
                'status' => $log->status,
                'durationMs' => $log->duration_ms,
                'credentialName' => $log->credential?->name,
                'createdAt' => $log->created_at?->toISOString(),
            ]),
            'pagination' => [
                'page' => $page->currentPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
                'lastPage' => $page->lastPage(),
            ],
        ]);
    }

    public function usage(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $start = now()->startOfDay()->subDays(29);
        $summary = $this->summary($userId, $start);
        $rows = IntegrationApiLog::query()->where('user_id', $userId)->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status BETWEEN 200 AND 399 THEN 1 ELSE 0 END) as successful')
            ->groupBy(DB::raw('DATE(created_at)'))->get()->keyBy('day');
        $daily = collect(range(0, 29))->map(function (int $offset) use ($start, $rows): array {
            $date = $start->copy()->addDays($offset)->toDateString();
            $row = $rows->get($date);
            $total = (int) ($row?->total ?? 0);
            $successful = (int) ($row?->successful ?? 0);

            return compact('date', 'total', 'successful') + ['failed' => $total - $successful];
        });

        return response()->json([
            'summary' => $summary + ['limit30d' => self::LIMIT_30D],
            'daily' => $daily,
        ]);
    }

    private function summary(int $userId, Carbon $since): array
    {
        $row = IntegrationApiLog::query()->where('user_id', $userId)->where('created_at', '>=', $since)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status BETWEEN 200 AND 399 THEN 1 ELSE 0 END) as successful')
            ->selectRaw('AVG(duration_ms) as average_latency')->first();
        $total = (int) ($row?->total ?? 0);
        $successful = (int) ($row?->successful ?? 0);

        return [
            'total' => $total,
            'successful' => $successful,
            'failed' => $total - $successful,
            'averageLatencyMs' => $row?->average_latency === null ? 0 : round((float) $row->average_latency, 2),
        ];
    }
}
