<?php

namespace App\Providers;

use App\Models\User;
use App\Services\ZarcRisks\ZarcRiskSnapshotCommand;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->commands([ZarcRiskSnapshotCommand::class]);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('manage-users', fn (User $user): bool => $user->role === 'superadmin');
        Gate::define('manage-alert-templates', fn (User $user): bool => $user->role === 'superadmin');
        Gate::define('view-climate-report-management', fn (User $user): bool => $user->role === 'superadmin');
        RateLimiter::for('integration-portal', fn (Request $request): array => [
            Limit::perMinute(60)->by('integration-portal:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('integration-sandbox', fn (Request $request): array => [
            Limit::perMinute(120)->by('integration-sandbox:'.hash('sha256', (string) $request->bearerToken().'|'.$request->ip())),
        ]);
        RateLimiter::for('climate-report-management', fn (Request $request): array => [
            Limit::perMinute(30)->by('climate-report-management:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('copernicus-read', fn (Request $request): array => [
            Limit::perMinute(480)->by('copernicus-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('productivity-analysis', fn (Request $request): array => [
            Limit::perMinute(6)->by('productivity-analysis:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('fire-photo-read', fn (Request $request): array => [
            Limit::perMinute(120)->by('fire-photo-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('georef-map', function (Request $request): array {
            $version = $request->query('version');
            $include = $request->query('include');
            $snapshotPage = is_string($version) && preg_match('/\A[a-f0-9]{64}\z/', $version)
                && ($include === 'fire' || (in_array($include, ['fire-alerts', 'fire-analysis'], true)
                    && filter_var($request->query('offset'), FILTER_VALIDATE_INT) > 0));

            return [
                Limit::perMinute($snapshotPage ? 600 : 60)
                    ->by('georef-map:'.($snapshotPage ? 'pages:' : 'refresh:').$request->user()->getAuthIdentifier()),
            ];
        });
        RateLimiter::for('climate-reports-read', fn (Request $request): array => [
            Limit::perMinute(120)->by('climate-reports-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('climate-reports-pdf', fn (Request $request): array => [
            Limit::perMinute(6)->by('climate-reports-pdf:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(20)->by('climate-reports-pdf:global'),
        ]);
        RateLimiter::for('assistant-read', fn (Request $request): array => [
            Limit::perMinute(120)->by('assistant-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('assistant-write', fn (Request $request): array => [
            Limit::perMinute(20)->by('assistant-write:'.$request->user()->getAuthIdentifier()),
        ]);

        // Em produção o frontend repassa a API por um proxy: vários usuários chegam com o mesmo IP e o X-Forwarded-For
        // não é confiável. Por isso cada fluxo de conta é limitado por e-mail, e o IP serve só como teto amplo.
        $accountEmail = static fn (Request $request): string => is_string($request->input('email'))
            ? mb_strtolower(trim($request->input('email'))) : '';

        RateLimiter::for('login', function (Request $request) use ($accountEmail): array {
            $email = $accountEmail($request);

            return [
                Limit::perMinute(5)->by(hash('sha256', $email.'|'.$request->ip())),
                Limit::perMinute(10)->by('login-email:'.hash('sha256', $email)),
                Limit::perMinute(60)->by('ip:'.$request->ip()),
            ];
        });

        foreach (['auth-register', 'auth-password-link', 'auth-password-reset'] as $name) {
            RateLimiter::for($name, fn (Request $request): array => [
                Limit::perHour(5)->by($name.'-email:'.hash('sha256', $accountEmail($request))),
                Limit::perHour(60)->by($name.'-ip:'.$request->ip()),
            ]);
        }

        RateLimiter::for('ana', fn (Request $request): array => [
            Limit::perMinute(20)->by('ana-user:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(50)->by('ana-global'),
        ]);

        RateLimiter::for('area-validation', fn (Request $request): array => [
            Limit::perMinute(30)->by('area-user:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(120)->by('area-global'),
        ]);

        RateLimiter::for('sicar-opportunities', fn (Request $request): array => [
            Limit::perMinute(20)->by('sicar-user:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(60)->by('sicar-global'),
        ]);
        RateLimiter::for('sicar-map', fn (Request $request): array => [
            Limit::perMinute(30)->by('sicar-map:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(90)->by('sicar-map:global'),
        ]);

        RateLimiter::for('weather-forecast', fn (Request $request): array => [
            Limit::perMinute(20)->by('weather-user:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(60)->by('weather-global'),
        ]);

        RateLimiter::for('official-weather', fn (Request $request): array => [
            Limit::perMinute(10)->by('official-weather-user:'.$request->user()->getAuthIdentifier()),
        ]);

        RateLimiter::for('official-history-read', fn (Request $request): array => [
            Limit::perMinute(60)->by('official-history-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('official-history-write', fn (Request $request): array => [
            Limit::perMinute(6)->by('official-history-write:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(20)->by('official-history-write:global'),
        ]);
        RateLimiter::for('field-inspections-read', fn (Request $request): array => [
            Limit::perMinute(60)->by('field-inspections-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('field-inspections-write', fn (Request $request): array => [
            Limit::perMinute(10)->by('field-inspections-write:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('field-inspections-pdf', fn (Request $request): array => [
            Limit::perMinute(6)->by('field-inspections-pdf:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(20)->by('field-inspections-pdf:global'),
        ]);
        RateLimiter::for('inspection-signing-read', fn (Request $request): array => [
            Limit::perMinute(30)->by('inspection-signing-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('inspection-signing-write', fn (Request $request): array => [
            Limit::perMinute(10)->by('inspection-signing-write:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('weather-occurrences-read', fn (Request $request): array => [
            Limit::perMinute(60)->by('weather-occurrences-read:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('weather-occurrences-write', fn (Request $request): array => [
            Limit::perMinute(10)->by('weather-occurrences-write:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('public-integrations', fn (Request $request): array => [
            Limit::perMinute(10)->by('public-integrations:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(30)->by('public-integrations:global'),
        ]);
        RateLimiter::for('zarc-risks', fn (Request $request): array => [
            Limit::perMinute(30)->by('zarc-risks:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('retention-preview', fn (Request $request): array => [
            Limit::perMinute(6)->by('retention-preview:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(12)->by('retention-preview:global'),
        ]);

        RateLimiter::for('forecast-configuration', fn (Request $request): array => [
            Limit::perMinute(60)->by('forecast-configuration-user:'.$request->user()->getAuthIdentifier()),
        ]);

        // Uma carteira grande exige dezenas de lotes; com cache quente cada lote responde em instantes.
        RateLimiter::for('forecast-intelligence', fn (Request $request): array => [
            Limit::perMinute(240)->by('forecast-intelligence-user:'.$request->user()->getAuthIdentifier()),
        ]);

        RateLimiter::for('climate-history-read', fn (Request $request): array => [
            Limit::perMinute(120)->by('climate-history-read-user:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('weather-monitor-read', fn (Request $request): array => [
            Limit::perMinute(120)->by('weather-monitor-read-user:'.$request->user()->getAuthIdentifier()),
        ]);
        RateLimiter::for('weather-monitor-write', fn (Request $request): array => [
            Limit::perMinute(20)->by('weather-monitor-write-user:'.$request->user()->getAuthIdentifier()),
        ]);

        RateLimiter::for('climate-history-write', fn (Request $request): array => [
            Limit::perMinute(30)->by('climate-history-write-user:'.$request->user()->getAuthIdentifier()),
        ]);

        RateLimiter::for('climate-history-findings', fn (Request $request): array => [
            Limit::perMinute(600)->by('climate-history-findings-user:'.$request->user()->getAuthIdentifier()),
        ]);

        RateLimiter::for('rs-stations', fn (Request $request): array => [
            Limit::perMinute(20)->by('rs-stations-user:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(60)->by('rs-stations-global'),
        ]);

        VerifyEmail::createUrlUsing(function (User $user): string {
            $path = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
            ], absolute: false);

            return rtrim((string) config('app.frontend_url'), '/')
                .'/auth/portal/laravel-verify?'.http_build_query(['link' => $path]);
        });

        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $query = http_build_query(['token' => $token, 'email' => $user->getEmailForPasswordReset()]);

            return rtrim((string) config('app.frontend_url'), '/').'/auth/portal/update-password?'.$query;
        });
    }
}
