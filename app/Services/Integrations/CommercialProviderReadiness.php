<?php

namespace App\Services\Integrations;

use App\Services\Assistant\OpenAi;
use App\Services\Proagro\OpenMeteoBudget;
use App\Services\Satellite\CopernicusClient;
use App\Services\Weather\OpenWeather;

class CommercialProviderReadiness
{
    public function __construct(
        private OpenMeteoBudget $meteo,
        private OpenWeather $weather,
        private CopernicusClient $copernicus,
        private OpenAi $ai,
    ) {}

    /**
     * Reuses the adapters' local gates. No HTTP, OAuth, billing, cache, database or job access.
     * Local eligibility is not credential, subscription, licence or cost verification.
     */
    public function report(): array
    {
        return [
            'format' => 'commercial-provider-readiness/1',
            'mode' => 'local_read_only',
            'generatedAt' => now()->utc()->toISOString(),
            'remoteSupported' => false,
            'externalRequests' => 0,
            'verification' => [
                'credentials' => 'not_checked',
                'license' => 'not_checked',
                'plan' => 'not_checked',
                'billing' => 'not_checked',
                'remoteQuota' => 'not_checked',
                'availability' => 'not_checked',
                'cost' => 'not_estimated',
            ],
            'providers' => [
                'open_meteo' => $this->provider('open_meteo', [
                    ...$this->meteo->configurationChecks(),
                    'curlAvailable' => function_exists('curl_init'),
                ], ['keyPresent']),
                'openweather' => $this->provider('openweather', $this->weather->configurationChecks(), ['keyPresent'], [
                    'forecastAlerts' => $this->flag('services.openweather.forecast_alerts_enabled'),
                ]),
                'copernicus' => $this->provider('copernicus', $this->copernicus->configurationChecks(), ['s3AccessKeyPresent', 's3SecretKeyPresent']),
                'openai' => $this->provider('openai', $this->ai->configurationChecks(), ['keyPresent'], [
                    'audio' => $this->flag('services.openai.audio_enabled'),
                ]),
            ],
        ];
    }

    private function provider(string $id, array $checks, array $presenceChecks, array $featureFlags = []): array
    {
        $flag = $this->flag('services.'.$id.'.enabled');
        $failed = array_keys(array_filter($checks, static fn (bool $passed): bool => ! $passed));
        $accepted = $flag['valid'] && $failed === [];
        $present = array_intersect_key($checks, array_flip($presenceChecks));

        return [
            'enabled' => $flag['enabled'],
            'enabledFlagValid' => $flag['valid'],
            'configurationPresent' => count($present) === count($presenceChecks) && ! in_array(false, $present, true),
            'localConfigurationAccepted' => $accepted,
            'readiness' => ! $flag['enabled'] ? 'blocked_disabled'
                : ($accepted ? 'locally_eligible_not_verified' : 'blocked_local_requirements'),
            'checks' => $checks,
            'blockers' => [
                ...($flag['enabled'] ? [] : ['providerDisabled']),
                ...($flag['valid'] ? [] : ['enabledFlagInvalid']),
                ...$failed,
            ],
            'featureFlags' => (object) $featureFlags,
        ];
    }

    private function flag(string $path): array
    {
        return ['enabled' => config($path) === true, 'valid' => is_bool(config($path))];
    }
}
