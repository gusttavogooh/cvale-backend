<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AlertTemplates;
use App\Services\NotificationPreferences;
use App\Services\Weather\WeatherMonitorAutomation;
use App\Services\Weather\WeatherOccurrenceAlerts;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AlertController extends Controller
{
    private const QUOTA_BYTES = 50 * 1024 * 1024 * 1024;

    private const SHARE_LIMIT = 50;

    public function index(Request $request, AlertTemplates $templates, WeatherMonitorAutomation $automation, WeatherOccurrenceAlerts $occurrences): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $alerts = [];
        $coverage = [
            [
                'source' => 'fire',
                'status' => 'unavailable',
                'message' => 'Os alertas de focos de calor ainda não foram migrados para o Laravel.',
            ],
            [
                'source' => 'states',
                'status' => 'partial',
                'message' => 'Somente os indícios meteorológicos privados admitem reconhecimento e reabertura de revisão. '
                    .'Revisão não confirma ocorrência ou dano. Os demais registros permanecem abertos; resolução geral não está disponível.',
            ],
            [
                'source' => 'templates',
                'status' => 'partial',
                'message' => 'Os modelos são aplicados aos alertas de aprovação e armazenamento. '
                    .'Os indícios meteorológicos preservam os critérios e a proveniência do snapshot, sem modelos de mensagem ou envio externo.',
            ],
        ];
        $weather = $occurrences->feed($user);
        array_push($alerts, ...$weather['alerts']);
        $coverage[] = $weather['coverage'];

        $summary = $user->role === 'superadmin'
            ? $this->approvalAlert()
            : $this->storageAlert($user);
        if ($summary !== null) {
            $key = $user->role === 'superadmin' ? 'users-pending-approval' : 'storage-quota';
            $alerts[] = $templates->apply($key, $summary);
        }

        $shares = $this->shareAlerts($user);
        array_push($alerts, ...array_slice($shares, 0, self::SHARE_LIMIT));
        if ($user->role !== 'superadmin') {
            array_push($alerts, ...$automation->notifications($user));
            $coverage[] = [
                'source' => 'weather_monitor',
                'status' => 'partial',
                'message' => 'São apresentadas as 50 notificações mais recentes de conclusão ou falha das verificações horárias autorizadas nesta conta. '
                    .'São estados de processamento, não alertas de ocorrência ou confirmação de dano. O agendamento depende do Laravel Scheduler e do fornecedor habilitado.',
            ];
        }
        if ($user->role === 'superadmin') {
            $coverage[] = [
                'source' => 'storage',
                'status' => 'unavailable',
                'message' => 'A central ainda não apresenta o armazenamento dos demais workspaces.',
            ];
        }
        if ($user->role === 'superadmin' || count($shares) > self::SHARE_LIMIT) {
            $message = $user->role === 'superadmin'
                ? 'São apresentados apenas os compartilhamentos destinados à sua conta.'
                : '';
            if (count($shares) > self::SHARE_LIMIT) {
                $message .= ' São exibidos os 50 compartilhamentos mais recentes; há outros não apresentados.';
            }
            $coverage[] = [
                'source' => 'file_shares',
                'status' => 'partial',
                'message' => trim($message),
            ];
        }

        $preferences = NotificationPreferences::for($user);
        $alerts = array_values(array_filter(
            $alerts,
            fn (array $alert): bool => NotificationPreferences::allowsAlert($preferences, $alert),
        ));
        $coverage = array_values(array_filter(
            $coverage,
            fn (array $item): bool => NotificationPreferences::allowsCoverage($preferences, $item),
        ));
        $coverage[] = [
            'source' => 'preferences',
            'status' => 'available',
            'message' => 'As preferências da conta foram aplicadas aos alertas e notificações internas desta consulta.',
        ];

        return response()->json(['viewerId' => (string) $user->getKey(), 'alerts' => $alerts, 'coverage' => $coverage])
            ->header('Cache-Control', 'private, no-store');
    }

    private function approvalAlert(): ?array
    {
        $pending = DB::table('users')->where('approval_status', 'pending')
            ->selectRaw('COUNT(*) AS total, MIN(created_at) AS first_created_at')->first();
        $total = (int) $pending->total;
        if ($total === 0) {
            return null;
        }

        return [
            'id' => 'users-pending-approval',
            'title' => 'Usuários aguardando aprovação',
            'message' => "{$total} usuário(s) aguardam análise do superadmin.",
            'severity' => $total >= 5 ? 'high' : 'medium',
            'status' => 'open',
            'module' => 'system',
            'audience' => ['superadmin'],
            'tenant' => 'global',
            'createdAt' => $this->date($pending->first_created_at),
        ];
    }

    private function storageAlert(User $user): ?array
    {
        $ownerId = $user->owner_id ?? $user->getKey();
        $usage = DB::table('stored_files')->where('owner_id', $ownerId)->whereNull('deleted_at')
            ->selectRaw('COUNT(*) AS total_files, COALESCE(SUM(size), 0) AS total_bytes, MAX(updated_at) AS last_activity')
            ->first();
        $bytes = filter_var((string) $usage->total_bytes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $files = filter_var((string) $usage->total_files, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($bytes === false || $files === false) {
            throw new RuntimeException('O uso de armazenamento retornou um valor inválido.');
        }
        if ($bytes < self::QUOTA_BYTES * 0.8) {
            return null;
        }

        $percent = $bytes / self::QUOTA_BYTES * 100;
        $severity = $percent >= 95 ? 'critical' : ($percent >= 90 ? 'high' : 'medium');

        return [
            'id' => "file-quota-{$ownerId}",
            'title' => 'Armazenamento próximo do limite',
            'message' => $this->formatBytes($bytes)." usados em {$files} arquivo(s), equivalente a "
                .number_format($percent, 1, '.', '').'% da referência de 50 GiB do workspace. '
                .'Esse limite ainda não é imposto pelo Laravel.',
            'severity' => $severity,
            'status' => 'open',
            'module' => 'fileManager',
            'audience' => ['cvale_proagro', 'cvale_vale_do_piquiri', 'cvale_dexis'],
            'tenant' => (string) $ownerId,
            'createdAt' => $this->date($usage->last_activity),
        ];
    }

    private function shareAlerts(User $user): array
    {
        $rows = DB::table('stored_file_share_notifications as notification')
            ->join('stored_file_shares as share', function (JoinClause $join): void {
                $join->on('share.file_id', '=', 'notification.file_id')
                    ->on('share.user_id', '=', 'notification.recipient_id');
            })
            ->join('stored_files as file', 'file.id', '=', 'notification.file_id')
            ->where('notification.recipient_id', $user->getKey())
            ->whereNull('file.deleted_at')
            ->whereNotExists(function (Builder $newer): void {
                $newer->selectRaw('1')->from('stored_file_share_notifications as latest')
                    ->whereColumn('latest.file_id', 'notification.file_id')
                    ->whereColumn('latest.recipient_id', 'notification.recipient_id')
                    ->whereColumn('latest.id', '>', 'notification.id');
            })
            ->orderByDesc('notification.created_at')->orderByDesc('notification.id')
            ->limit(self::SHARE_LIMIT + 1)
            ->get([
                'notification.id', 'notification.sender_name', 'notification.created_at',
                'file.name as file_name', 'share.permission',
            ]);

        return $rows->map(function (object $row) use ($user): array {
            if (! in_array($row->permission, ['view', 'edit'], true)) {
                throw new RuntimeException('Permissão de compartilhamento inválida.');
            }
            $permission = $row->permission === 'edit' ? 'pode editar' : 'somente visualização';

            return [
                'id' => "file-share-{$row->id}",
                'title' => 'Novo arquivo compartilhado',
                'message' => "{$row->sender_name} compartilhou \"{$row->file_name}\" com você ({$permission}).",
                'severity' => 'info',
                'status' => 'open',
                'module' => 'fileManager',
                'audience' => [$user->role],
                'createdAt' => $this->date($row->created_at),
            ];
        })->all();
    }

    private function date(?string $date): string
    {
        if ($date === null || $date === '') {
            throw new RuntimeException('Data de alerta ausente.');
        }

        return Carbon::parse($date, 'UTC')->utc()->toISOString();
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $unit = 0;
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, $size >= 10 || $unit === 0 ? 0 : 1, '.', '').' '.$units[$unit];
    }
}
