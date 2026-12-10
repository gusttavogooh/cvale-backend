<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AlertTemplates
{
    private const DEFINITIONS = [
        ['key' => 'fire-nearby', 'label' => 'Foco de calor próximo', 'description' => 'FIRMS detecta um foco até 15 km de um talhão.'],
        ['key' => 'weather-official', 'label' => 'Alerta meteorológico oficial', 'description' => 'Aviso oficial de um município, agrupado por janela, com a lista de glebas afetadas.'],
        ['key' => 'weather-monitor', 'label' => 'Risco meteorológico por gleba', 'description' => 'Risco de previsão modelada por tipo, município e janela, com as glebas afetadas; não é um alerta oficial.'],
        ['key' => 'storage-quota', 'label' => 'Quota de armazenamento', 'description' => 'Workspace se aproxima do limite de arquivos.'],
        ['key' => 'users-pending-approval', 'label' => 'Usuários pendentes', 'description' => 'Usuários aguardam aprovação do superadmin.'],
    ];

    private const VARIABLES = ['{{title}}', '{{message}}', '{{tenant}}', '{{severity}}'];

    public function keys(): array
    {
        return array_column(self::DEFINITIONS, 'key');
    }

    public function payload(): array
    {
        $overrides = DB::table('alert_message_templates')
            ->whereIn('template_key', $this->keys())
            ->get(['template_key', 'title_template', 'message_template'])
            ->keyBy('template_key');
        $templates = array_map(function (array $definition) use ($overrides): array {
            $override = $overrides->get($definition['key']);

            return [
                ...$definition,
                'titleTemplate' => $override?->title_template ?? '{{title}}',
                'messageTemplate' => $override?->message_template ?? '{{message}}',
            ];
        }, self::DEFINITIONS);

        $ready = DB::table('users')->where('approval_status', 'approved')
            ->where('member_status', 'active')->whereNotNull('email_verified_at');
        $recipients = (clone $ready)->whereIn('role', array_values(array_diff(User::VALID_ROLES, ['superadmin'])));
        $accounts = (clone $recipients)->selectRaw('COUNT(DISTINCT COALESCE(owner_id, id)) AS total')->first();

        return [
            'templates' => $templates,
            'delivery' => [
                'activeRecipients' => (clone $recipients)->count(),
                'activeAccounts' => (int) $accounts->total,
                'superadmins' => (clone $ready)->where('role', 'superadmin')->count(),
                'customizedTemplates' => $overrides->count(),
                'totalTemplates' => count(self::DEFINITIONS),
            ],
            'variables' => self::VARIABLES,
        ];
    }

    public function save(string $key, string $title, string $message, User $actor): void
    {
        $now = now();
        DB::table('alert_message_templates')->upsert([[
            'template_key' => $key,
            'title_template' => $title,
            'message_template' => $message,
            'updated_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['template_key'], ['title_template', 'message_template', 'updated_by', 'updated_at']);
    }

    public function apply(string $key, array $alert): array
    {
        $template = DB::table('alert_message_templates')->where('template_key', $key)
            ->first(['title_template', 'message_template']);
        if ($template === null) {
            return $alert;
        }

        $values = [$alert['title'], $alert['message'], $alert['tenant'] ?: 'plataforma', $alert['severity']];
        $alert['title'] = str_replace(self::VARIABLES, $values, $template->title_template);
        $alert['message'] = str_replace(self::VARIABLES, $values, $template->message_template);

        return $alert;
    }
}
