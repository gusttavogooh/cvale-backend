<?php

namespace App\Services\Communications;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class Invites
{
    public function __construct(private Store $store, private Delivery $delivery) {}

    public function create(User $actor, array $input): array
    {
        Brevo::assertSupportedChannel($input['channel'] ?? null);
        [$invite, $event] = DB::transaction(function () use ($actor, $input): array {
            $workspace = $this->store->lockWorkspace($actor);
            $email = mb_strtolower($input['email']);
            $duplicate = $this->store->scoped('comm_invites', $actor)
                ->where('email', $email)->where('tenant', $input['tenant'])->where('status', 'pending')
                ->where('expires_at', '>', now())->first(['id']);
            if ($duplicate) {
                throw new CommunicationException('Já existe um convite pendente. Utilize a ação de reenvio.', 409, ['inviteId' => $duplicate->id]);
            }

            $template = ($input['templateId'] ?? '') === '' ? null : $this->store->template($actor, $input['templateId']);
            if ($template && ($template->channel !== $input['channel'] || $template->category !== 'invite' || $template->status !== 'active')) {
                throw new CommunicationException('Selecione um template de convite ativo para o canal solicitado.');
            }

            // Invitations notify about registration; they never grant roles, membership or approval.
            $url = $this->registrationUrl();
            $variables = [
                ...($input['variables'] ?? []),
                'nome' => Str::headline(Str::before($email, '@')),
                'email' => $email, 'convidado_por' => $actor->name,
                'tenant' => $input['tenant'], 'role' => $input['role'], 'link_convite' => $url,
            ];
            $subject = $this->render($template?->subject ?? 'Convite Cvale', $variables);
            $body = $this->render($template?->body ?? "Você foi convidado por {{convidado_por}} para {{tenant}}.\n"
                ."Perfil solicitado: {{role}}.\nAcesse a plataforma: {{link_convite}}\n"
                .'O acesso continua sujeito a cadastro, confirmação do e-mail e aprovação pela administração.', $variables);
            if (mb_strlen($subject) > 500 || mb_strlen($body) > 100000) {
                throw new CommunicationException('O conteúdo do convite excede o limite permitido.');
            }

            $id = (string) Str::uuid();
            DB::table('comm_invites')->insert([
                'id' => $id, 'workspace_id' => $workspace, 'invited_by' => $actor->getKey(),
                'invited_by_name' => $actor->name, 'email' => $email, 'phone' => ($input['phone'] ?? '') === '' ? null : $input['phone'],
                'role' => $input['role'], 'tenant' => $input['tenant'], 'channel' => $input['channel'],
                'template_id' => $template?->id, 'template_name' => $template?->name ?? 'Convite à plataforma',
                'subject' => $subject, 'body' => $body, 'registration_url' => $url,
                'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $invite = $this->store->invite($actor, $id);
            $event = $this->store->queueDelivery($actor, $this->message($invite), $template, $id);

            return [$invite, $event];
        });

        return $this->dispatch($actor, $invite, $event);
    }

    public function update(User $actor, string $id, string $action): array
    {
        [$invite, $event] = DB::transaction(function () use ($actor, $id, $action): array {
            $this->store->lockWorkspace($actor);
            $invite = $this->store->invite($actor, $id);
            if ($invite->status === 'accepted') {
                throw new CommunicationException('Um convite aceito não pode ser reenviado ou revogado.', 409);
            }
            if ($action === 'revoke') {
                $this->store->scoped('comm_invites', $actor)->where('id', $id)->update(['status' => 'revoked', 'updated_at' => now()]);

                return [$this->store->invite($actor, $id), null];
            }
            Brevo::assertSupportedChannel($invite->channel);
            if ($invite->status === 'revoked') {
                throw new CommunicationException('Um convite revogado não pode ser reenviado.', 409);
            }
            if ($invite->delivery_status === 'queued') {
                throw new CommunicationException('Há um envio em andamento ou com resultado desconhecido. Verifique no provedor antes de reenviar.', 409);
            }
            $this->store->scoped('comm_invites', $actor)->where('id', $id)->update([
                'status' => 'pending', 'delivery_status' => 'queued', 'last_error' => null, 'updated_at' => now(),
            ]);
            $template = $invite->template_id === null ? null : (object) ['id' => $invite->template_id, 'name' => $invite->template_name];
            $event = $this->store->queueDelivery($actor, $this->message($invite), $template, $id);

            return [$invite, $event];
        });

        return $event === null ? ['invite' => $this->store->inviteData($invite)] : $this->dispatch($actor, $invite, $event);
    }

    private function dispatch(User $actor, object $invite, object $event): array
    {
        try {
            $result = $this->delivery->dispatch($event, $this->message($invite));
        } catch (CommunicationException $error) {
            $current = $this->currentInvite($actor, $invite->id);
            throw new CommunicationException($error->getMessage(), $error->status, [
                ...$error->details, 'inviteId' => $invite->id, ...($current === null ? [] : ['invite' => $current]),
            ]);
        }

        $current = $this->currentInvite($actor, $invite->id);
        if ($current === null) {
            throw new CommunicationException(
                'O Brevo aceitou a mensagem, mas não foi possível consultar o convite. Verifique o histórico antes de reenviar.',
                503, ['providerAccepted' => true, 'deliveryStatus' => 'sent', 'deliveryId' => $event->id, 'inviteId' => $invite->id],
            );
        }

        return [...$result, 'invite' => $current];
    }

    private function currentInvite(User $actor, string $id): ?array
    {
        try {
            return $this->store->inviteData($this->store->invite($actor, $id));
        } catch (Throwable $error) {
            Log::error('Falha ao consultar convite após envio.', ['invite_id' => $id, 'exception_type' => $error::class]);

            return null;
        }
    }

    private function message(object $invite): array
    {
        return [
            'channel' => $invite->channel, 'recipient' => $invite->channel === 'email' ? $invite->email : $invite->phone,
            'subject' => $invite->subject, 'text' => $invite->body,
        ];
    }

    private function render(string $text, array $variables): string
    {
        return preg_replace_callback('/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/', function (array $match) use ($variables): string {
            $value = $variables[$match[1]] ?? null;
            if (! is_string($value) || trim($value) === '') {
                throw new CommunicationException('Preencha todas as variáveis do template de convite.');
            }

            return $value;
        }, $text);
    }

    private function registrationUrl(): string
    {
        $url = config('app.frontend_url');
        if (! is_string($url) || strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            throw new CommunicationException('O endereço da plataforma não está configurado no backend.', 503);
        }

        return rtrim($url, '/');
    }
}
