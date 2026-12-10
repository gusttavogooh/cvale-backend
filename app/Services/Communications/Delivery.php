<?php

namespace App\Services\Communications;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Delivery
{
    public function __construct(private Store $store, private Brevo $brevo) {}

    public function send(User $actor, array $input): array
    {
        Brevo::assertSupportedChannel($input['channel'] ?? null);
        $subject = $input['subject'] ?? '';
        $html = $input['html'] ?? '';
        $message = [
            'channel' => $input['channel'], 'recipient' => $input['recipient'], 'text' => $input['text'],
            'subject' => $subject === '' ? 'Cvale' : $subject, 'html' => $html === '' ? null : $html,
        ];
        $event = DB::transaction(function () use ($actor, $input, $message): object {
            $this->store->lockWorkspace($actor);
            $template = ($input['templateId'] ?? '') === '' ? null : $this->store->template($actor, $input['templateId']);
            if ($template && $template->channel !== $message['channel']) {
                throw new CommunicationException('O canal deve ser o mesmo do template.');
            }

            return $this->store->queueDelivery($actor, $message, $template);
        });

        return $this->dispatch($event, $message);
    }

    public function dispatch(object $event, array $message): array
    {
        Brevo::assertSupportedChannel($message['channel'] ?? null);
        try {
            $providerId = $this->brevo->send($message);
        } catch (BrevoException $error) {
            try {
                $this->store->finishDelivery($event, $error->uncertain ? 'queued' : 'failed', null, $error);
            } catch (Throwable $storageError) {
                $this->logStorageFailure($event, $storageError);
                throw new CommunicationException(
                    $error->getMessage().' Não foi possível atualizar o histórico. Verifique antes de reenviar.',
                    503, [...$error->details, 'deliveryId' => $event->id],
                );
            }

            throw new CommunicationException($error->getMessage(), $error->status, [
                ...$error->details, 'deliveryId' => $event->id,
            ]);
        }

        try {
            $this->store->finishDelivery($event, 'sent', $providerId);
        } catch (Throwable $error) {
            $this->logStorageFailure($event, $error);
            throw new CommunicationException(
                'O Brevo aceitou a mensagem, mas a atualização do histórico falhou. Não reenvie antes de verificar no provedor.',
                503, ['providerAccepted' => true, 'deliveryStatus' => 'sent', 'deliveryId' => $event->id],
            );
        }

        return [
            'ok' => true, 'provider' => 'brevo', 'channel' => $message['channel'],
            'recipient' => $message['recipient'], 'providerMessageId' => $providerId,
            'deliveryStatus' => 'sent', 'deliveryId' => $event->id,
        ];
    }

    private function logStorageFailure(object $event, Throwable $error): void
    {
        Log::error('Falha ao atualizar histórico de comunicação.', [
            'delivery_id' => $event->id, 'exception_type' => $error::class,
        ]);
    }
}
