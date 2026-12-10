<?php

namespace App\Services\Communications;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Store
{
    private const TEMPLATE_FIELDS = ['name', 'description', 'channel', 'category', 'subject', 'preheader', 'body', 'variables', 'status'];

    public function workspaceId(User $user): int
    {
        return (int) ($user->owner_id ?? $user->getKey());
    }

    public function lockWorkspace(User $actor): int
    {
        $id = $this->workspaceId($actor);
        $workspace = User::query()->lockForUpdate()->find($id);
        $current = $id === (int) $actor->getKey() ? $workspace : User::find($actor->getKey());
        if (! $workspace || ! $current?->isAccountReady() || $current->role !== 'superadmin'
            || $this->workspaceId($current) !== $id) {
            throw new CommunicationException('Acesso ao workspace indisponível. Atualize a sessão.', 403);
        }

        return $id;
    }

    public function scoped(string $table, User $actor): Builder
    {
        return DB::table($table)->where('workspace_id', $this->workspaceId($actor));
    }

    public function state(User $actor): array
    {
        return [
            'templates' => $this->scoped('comm_templates', $actor)->whereNull('deleted_at')
                ->orderByDesc('updated_at')->orderBy('id')->get()->map($this->templateData(...))->all(),
            'invites' => $this->invites($actor),
            'deliveryLog' => $this->scoped('comm_delivery_log', $actor)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(500)->get()->map($this->deliveryData(...))->all(),
            'auditLog' => $this->scoped('comm_audit_log', $actor)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()->map($this->auditData(...))->all(),
            'deliveryConfirmation' => 'not_available',
            'inviteAcceptance' => 'registration_and_approval',
        ];
    }

    public function invites(User $actor): array
    {
        return $this->scoped('comm_invites', $actor)->orderByDesc('created_at')->orderByDesc('id')
            ->get()->map($this->inviteData(...))->all();
    }

    public function template(User $actor, string $id): object
    {
        $template = $this->scoped('comm_templates', $actor)->where('id', $id)->whereNull('deleted_at')->first();
        if (! $template) {
            throw new CommunicationException('Template não encontrado.', 404);
        }

        return $template;
    }

    public function invite(User $actor, string $id): object
    {
        $invite = $this->scoped('comm_invites', $actor)->where('id', $id)->first();
        if (! $invite) {
            throw new CommunicationException('Convite não encontrado.', 404);
        }

        return $invite;
    }

    public function saveTemplate(User $actor, array $input, ?string $ip): array
    {
        Brevo::assertSupportedChannel($input['channel'] ?? null);

        return DB::transaction(function () use ($actor, $input, $ip): array {
            $workspace = $this->lockWorkspace($actor);
            $id = $input['id'] ?? '';
            if ($id === '') {
                $id = (string) Str::uuid();
            }
            $previous = $this->scoped('comm_templates', $actor)->where('id', $id)->whereNull('deleted_at')->first();
            if ($previous) {
                Brevo::assertSupportedChannel($previous->channel);
            }
            if (! $previous && DB::table('comm_templates')->where('id', $id)->exists()) {
                throw new CommunicationException('Template não encontrado.', 404);
            }

            $subject = $input['subject'] ?? null;
            $preheader = $input['preheader'] ?? null;
            $values = [
                'name' => $input['name'],
                'description' => $input['description'] ?? '',
                'channel' => $input['channel'],
                'category' => $input['category'],
                'subject' => $subject === '' ? null : $subject,
                'preheader' => $preheader === '' ? null : $preheader,
                'body' => $input['body'],
                'variables' => json_encode($input['variables'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'status' => $input['status'],
                'updated_by' => $actor->getKey(),
                'updated_by_name' => $actor->name,
                'updated_at' => now(),
            ];
            if ($previous) {
                $this->scoped('comm_templates', $actor)->where('id', $id)->update($values);
            } else {
                DB::table('comm_templates')->insert([
                    'id' => $id, 'workspace_id' => $workspace, 'created_by' => $actor->getKey(),
                    'created_at' => now(), ...$values,
                ]);
            }

            $saved = $this->template($actor, $id);
            $changes = [];
            foreach (self::TEMPLATE_FIELDS as $field) {
                $before = $previous?->{$field};
                $after = $saved->{$field};
                if ($before !== $after) {
                    $changes[] = ['field' => $field, 'before' => $before, 'after' => $after];
                }
            }
            $action = match (true) {
                $previous === null => 'created',
                $previous->status !== 'archived' && $saved->status === 'archived' => 'archived',
                $previous->status === 'archived' && $saved->status !== 'archived' => 'restored',
                $previous->status !== 'active' && $saved->status === 'active' => 'published',
                default => 'updated',
            };
            $this->audit($actor, $saved, $action, $changes, $ip);

            return $this->templateData($saved);
        });
    }

    public function deleteTemplate(User $actor, string $id, ?string $ip): void
    {
        DB::transaction(function () use ($actor, $id, $ip): void {
            $this->lockWorkspace($actor);
            $template = $this->template($actor, $id);
            Brevo::assertSupportedChannel($template->channel);
            $this->scoped('comm_templates', $actor)->where('id', $id)->update([
                'deleted_at' => now(), 'status' => 'archived', 'updated_at' => now(),
                'updated_by' => $actor->getKey(), 'updated_by_name' => $actor->name,
            ]);
            $this->audit($actor, $template, 'archived', [
                ['field' => 'status', 'before' => $template->status, 'after' => 'archived'],
            ], $ip, 'Modelo excluído; histórico preservado.');
        });
    }

    public function queueDelivery(User $actor, array $message, ?object $template = null, ?string $inviteId = null): object
    {
        Brevo::assertSupportedChannel($message['channel'] ?? null);
        $id = (string) Str::uuid();
        DB::table('comm_delivery_log')->insert([
            'id' => $id,
            'workspace_id' => $this->workspaceId($actor),
            'user_id' => $actor->getKey(),
            'template_id' => $template?->id,
            'invite_id' => $inviteId,
            'template_name' => $template?->name ?? ($inviteId ? 'Convite à plataforma' : 'Envio manual'),
            'channel' => $message['channel'],
            'recipient' => $message['recipient'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->scoped('comm_delivery_log', $actor)->where('id', $id)->first();
    }

    public function finishDelivery(object $event, string $status, ?string $providerId, ?BrevoException $error = null): void
    {
        DB::transaction(function () use ($event, $status, $providerId, $error): void {
            $now = now();
            $attempted = $error === null || $error->attempted;
            $updated = DB::table('comm_delivery_log')->where('id', $event->id)->update([
                'status' => $status,
                'provider_message_id' => $providerId,
                'error_code' => $error?->details['code'],
                'error_message' => $error?->getMessage(),
                'attempted_at' => $attempted ? $event->created_at : null,
                'accepted_at' => $status === 'sent' ? $now : null,
                'updated_at' => $now,
            ]);
            if ($updated !== 1) {
                throw new CommunicationException('O registro do envio não está disponível para atualização.', 503);
            }

            if ($status === 'sent' && $event->template_id !== null) {
                DB::table('comm_templates')->where('workspace_id', $event->workspace_id)
                    ->where('id', $event->template_id)->increment('sent_count', 1, ['last_sent_at' => $now]);
            }
            if ($event->invite_id !== null) {
                $values = ['delivery_status' => $status, 'last_error' => $error?->getMessage(), 'updated_at' => $now];
                if ($attempted) {
                    $values['attempts'] = DB::raw('attempts + 1');
                }
                if ($status === 'sent') {
                    $values['sent_at'] = $now;
                    $values['expires_at'] = $now->copy()->addDays(7);
                }
                DB::table('comm_invites')->where('workspace_id', $event->workspace_id)
                    ->where('id', $event->invite_id)->update($values);
            }
        });
    }

    public function templateData(object $row): array
    {
        return [
            'id' => $row->id, 'name' => $row->name, 'description' => $row->description,
            'channel' => $row->channel, 'category' => $row->category,
            'subject' => $row->subject, 'preheader' => $row->preheader, 'body' => $row->body,
            'variables' => json_decode($row->variables, true, flags: JSON_THROW_ON_ERROR),
            'status' => $row->status, 'updatedAt' => $this->date($row->updated_at),
            'updatedBy' => $row->updated_by_name,
            'lastSentAt' => $this->date($row->last_sent_at), 'sentCount' => (int) $row->sent_count,
            'deliveryRate' => 0, 'openRate' => null, 'clickRate' => null,
        ];
    }

    public function inviteData(object $row): array
    {
        $status = $row->status === 'pending' && Carbon::parse($row->expires_at)->isPast() ? 'expired' : $row->status;

        return [
            'id' => $row->id, 'email' => $row->email, 'phone' => $row->phone, 'role' => $row->role,
            'tenant' => $row->tenant, 'status' => $status, 'channel' => $row->channel,
            'sentAt' => $this->date($row->sent_at), 'acceptedAt' => $this->date($row->accepted_at),
            'expiresAt' => $this->date($row->expires_at), 'createdAt' => $this->date($row->created_at),
            'invitedBy' => $row->invited_by_name,
            'invitedById' => $row->invited_by === null ? null : (string) $row->invited_by,
            'attempts' => (int) $row->attempts, 'deliveryStatus' => $row->delivery_status,
            'errorMessage' => $row->last_error,
            'linkToken' => null, 'registrationUrl' => $row->registration_url,
            'acceptanceMode' => 'registration_and_approval',
        ];
    }

    private function deliveryData(object $row): array
    {
        return [
            'id' => $row->id, 'templateId' => $row->template_id ?? 'manual', 'templateName' => $row->template_name,
            'inviteId' => $row->invite_id, 'channel' => $row->channel, 'recipient' => $row->recipient,
            'status' => $row->status, 'timestamp' => $this->date($row->created_at),
            'provider' => $row->provider, 'providerMessageId' => $row->provider_message_id,
            'errorMessage' => $row->error_message, 'errorCode' => $row->error_code,
        ];
    }

    private function auditData(object $row): array
    {
        return [
            'id' => $row->id, 'templateId' => $row->template_id ?? '', 'templateName' => $row->template_name,
            'channel' => $row->channel, 'action' => $row->action, 'actor' => $row->actor,
            'actorEmail' => $row->actor_email, 'ipAddress' => $row->ip_address,
            'timestamp' => $this->date($row->created_at),
            'changes' => json_decode($row->changes, true, flags: JSON_THROW_ON_ERROR), 'note' => $row->note,
        ];
    }

    private function audit(User $actor, object $template, string $action, array $changes, ?string $ip, ?string $note = null): void
    {
        DB::table('comm_audit_log')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $this->workspaceId($actor),
            'actor_id' => $actor->getKey(), 'template_id' => $template->id, 'template_name' => $template->name,
            'channel' => $template->channel, 'action' => $action, 'actor' => $actor->name,
            'actor_email' => $actor->email, 'ip_address' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'note' => $note, 'created_at' => now(),
        ]);
    }

    private function date(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toISOString();
    }
}
