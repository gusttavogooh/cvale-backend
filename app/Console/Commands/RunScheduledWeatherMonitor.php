<?php

namespace App\Console\Commands;

use App\Services\Weather\WeatherMonitorAutomation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('weather:monitor-due {--limit=10} {--subscription= : Processar somente um agendamento}')]
#[Description('Processa um lote das operações com agendamento meteorológico autorizado e vencido')]
class RunScheduledWeatherMonitor extends Command
{
    public function handle(WeatherMonitorAutomation $automation): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
        $subscription = $this->option('subscription');
        if ($limit === false || ($subscription !== null && (! is_string($subscription) || ! Str::isUuid($subscription)))) {
            $this->error('Informe um limite de 1 a 20 e, opcionalmente, o UUID do agendamento.');

            return self::FAILURE;
        }
        $result = $automation->runDue($limit, $subscription === null ? null : strtolower($subscription));
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
