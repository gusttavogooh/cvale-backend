<?php

use App\Http\Controllers\AccountAddressController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\AlertTemplateController;
use App\Http\Controllers\AnaController;
use App\Http\Controllers\Auth\SuperadminUserController;
use App\Http\Controllers\Auth\UserApprovalController;
use App\Http\Controllers\ClimateReportController;
use App\Http\Controllers\ClimateReportManagementController;
use App\Http\Controllers\ClimateScanController;
use App\Http\Controllers\CopernicusInsightsController;
use App\Http\Controllers\FileManagerController;
use App\Http\Controllers\FirePhotoReportController;
use App\Http\Controllers\GeorefMapController;
use App\Http\Controllers\HorizonAssistantController;
use App\Http\Controllers\IntegrationPortalController;
use App\Http\Controllers\IntegrationPortalCredentialController;
use App\Http\Controllers\IntegrationPortalWebhookController;
use App\Http\Controllers\IntegrationPortalWorkflowController;
use App\Http\Controllers\IntegrationSandboxStatusController;
use App\Http\Controllers\IntegrationStatusController;
use App\Http\Controllers\IntegrationWorkflowFileController;
use App\Http\Controllers\OfficialWeatherController;
use App\Http\Controllers\ProagroAreaValidationController;
use App\Http\Controllers\ProagroCropContextController;
use App\Http\Controllers\ProagroOperationController;
use App\Http\Controllers\ProagroOpportunityController;
use App\Http\Controllers\ProagroPlotCropController;
use App\Http\Controllers\ProagroProductivityController;
use App\Http\Controllers\ProagroWeatherForecastController;
use App\Http\Controllers\ProductivityAnalysisController;
use App\Http\Controllers\RsStationsController;
use App\Http\Controllers\SicarMapController;
use App\Http\Controllers\StoredFileContentController;
use App\Http\Controllers\SupportRequestController;
use App\Http\Controllers\WeatherController;
use App\Http\Controllers\WeatherForecastIntelligenceController;
use App\Http\Controllers\WeatherMonitorController;
use App\Http\Controllers\WeatherMonitorScheduleController;
use App\Http\Middleware\AuthenticateSandboxCredential;
use App\Http\Middleware\EnsureAccountReady;
use App\Http\Middleware\EnsureCvaleApiRole;
use App\Http\Middleware\EnsureExpectedSessionUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class]);

Route::patch('/superadmin/users/{id}/approval', [UserApprovalController::class, 'update'])
    ->middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class, 'can:manage-users']);

Route::middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class, 'can:manage-users'])
    ->prefix('/superadmin/users')->group(function (): void {
        Route::get('/', [SuperadminUserController::class, 'index']);
        Route::post('/', [SuperadminUserController::class, 'store']);
        Route::patch('/{id}', [SuperadminUserController::class, 'update']);
        Route::patch('/{id}/role', [SuperadminUserController::class, 'updateRole']);
        Route::delete('/{id}', [SuperadminUserController::class, 'destroy']);
    });

Route::middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class, 'can:manage-alert-templates'])
    ->group(function (): void {
        Route::get('/alert-templates', [AlertTemplateController::class, 'index']);
        Route::put('/alert-templates', [AlertTemplateController::class, 'update']);
    });

Route::get('/files/{id}/content', StoredFileContentController::class)
    ->middleware('signed:relative')->name('files.content');

Route::get('/integration/v1/status', IntegrationSandboxStatusController::class)
    ->middleware([AuthenticateSandboxCredential::class, 'throttle:integration-sandbox']);
Route::post('/integration/v1/workflows/{id}/execute', [IntegrationPortalWorkflowController::class, 'executeApi'])
    ->whereUuid('id')->middleware([AuthenticateSandboxCredential::class, 'throttle:integration-sandbox']);
Route::middleware([AuthenticateSandboxCredential::class, 'throttle:integration-sandbox'])
    ->prefix('/integration/v1/files')->group(function (): void {
        Route::post('/', [IntegrationWorkflowFileController::class, 'store']);
        Route::get('/{id}/content', [IntegrationWorkflowFileController::class, 'show'])->whereUuid('id');
    });
Route::match(['post', 'put', 'patch', 'delete', 'options'], '/integration/v1/status', static function () {
    return response()->json(['message' => 'Método não permitido.'], 405);
});

Route::middleware([
    'auth:sanctum',
    EnsureExpectedSessionUser::class,
    EnsureAccountReady::class,
    EnsureCvaleApiRole::class,
    'throttle:integration-portal',
])->prefix('/integration-portal')->group(function (): void {
    Route::get('/overview', [IntegrationPortalController::class, 'overview']);
    Route::get('/credentials', [IntegrationPortalCredentialController::class, 'index']);
    Route::post('/credentials', [IntegrationPortalCredentialController::class, 'store']);
    Route::post('/credentials/{id}/rotate', [IntegrationPortalCredentialController::class, 'rotate'])->whereUuid('id');
    Route::delete('/credentials/{id}', [IntegrationPortalCredentialController::class, 'destroy'])->whereUuid('id');
    Route::get('/webhooks', [IntegrationPortalWebhookController::class, 'index']);
    Route::post('/webhooks', [IntegrationPortalWebhookController::class, 'store']);
    Route::patch('/webhooks/{id}', [IntegrationPortalWebhookController::class, 'update'])->whereUuid('id');
    Route::post('/webhooks/{id}/rotate-secret', [IntegrationPortalWebhookController::class, 'rotateSecret'])->whereUuid('id');
    Route::delete('/webhooks/{id}', [IntegrationPortalWebhookController::class, 'destroy'])->whereUuid('id');
    Route::post('/webhooks/{id}/test', [IntegrationPortalWebhookController::class, 'test'])->whereUuid('id');
    Route::get('/workflows', [IntegrationPortalWorkflowController::class, 'index']);
    Route::post('/workflows', [IntegrationPortalWorkflowController::class, 'store']);
    Route::patch('/workflows/{id}', [IntegrationPortalWorkflowController::class, 'update'])->whereUuid('id');
    Route::delete('/workflows/{id}', [IntegrationPortalWorkflowController::class, 'destroy'])->whereUuid('id');
    Route::post('/workflows/{id}/execute', [IntegrationPortalWorkflowController::class, 'execute'])->whereUuid('id');
    Route::post('/workflow-runs/{id}/replay', [IntegrationPortalWorkflowController::class, 'replay'])->whereUuid('id');
    Route::get('/logs', [IntegrationPortalController::class, 'logs']);
    Route::get('/usage', [IntegrationPortalController::class, 'usage']);
});

Route::middleware(['auth:sanctum', EnsureExpectedSessionUser::class, EnsureAccountReady::class])->group(function (): void {
    Route::get('/superadmin/climate-reports', ClimateReportManagementController::class)
        ->middleware(['can:view-climate-report-management', 'throttle:climate-report-management']);
    Route::get('/fire-report', [FirePhotoReportController::class, 'index'])->middleware('throttle:fire-photo-read');
    Route::get('/climate-occurrence-report', [ClimateReportController::class, 'index'])->middleware('throttle:climate-reports-read');
    Route::post('/climate-occurrence-report/pdf', [ClimateReportController::class, 'pdf'])->middleware('throttle:climate-reports-pdf');
    Route::get('/proagro/operations/plot-reports', [ClimateReportController::class, 'documents'])->middleware('throttle:climate-reports-read');
    Route::get('/horizon-assist', [HorizonAssistantController::class, 'index'])->middleware('throttle:assistant-read');
    Route::post('/horizon-assist', [HorizonAssistantController::class, 'store'])->middleware('throttle:assistant-write');
    Route::put('/horizon-assist', [HorizonAssistantController::class, 'update'])->middleware('throttle:assistant-write');
    Route::delete('/horizon-assist', [HorizonAssistantController::class, 'destroy'])->middleware('throttle:assistant-write');
    Route::post('/horizon-assist/voice', [HorizonAssistantController::class, 'voice'])->middleware('throttle:assistant-write');
    Route::post('/horizon-assist/tts', [HorizonAssistantController::class, 'tts'])->middleware('throttle:assistant-write');
    Route::get('/alerts', [AlertController::class, 'index']);
    Route::get('/integrations/status', IntegrationStatusController::class);
    Route::get('/copernicus', CopernicusInsightsController::class)->middleware('throttle:copernicus-read');
    Route::post('/productivity-analysis', ProductivityAnalysisController::class)->middleware('throttle:productivity-analysis');
    Route::get('/weather', WeatherController::class)->middleware('throttle:60,1');
    Route::post('/official-weather/current', OfficialWeatherController::class)->middleware('throttle:official-weather');
    Route::get('/weather-forecast-intelligence', [WeatherForecastIntelligenceController::class, 'show'])->middleware('throttle:forecast-configuration');
    Route::post('/weather-forecast-intelligence', WeatherForecastIntelligenceController::class)->middleware('throttle:forecast-intelligence');
    Route::get('/georef-map', [GeorefMapController::class, 'index'])->middleware('throttle:georef-map');
    Route::get('/sicar', SicarMapController::class)->middleware('throttle:sicar-map');
    Route::post('/georef-user-vector', [GeorefMapController::class, 'update'])->middleware('throttle:20,1');
    Route::get('/fire-report/connections', [GeorefMapController::class, 'connections'])->middleware('throttle:30,1');
    Route::post('/fire-report/connections', [GeorefMapController::class, 'saveConnections'])->middleware('throttle:10,1');
    Route::get('/ana/stations', [AnaController::class, 'stations'])->middleware('throttle:ana');
    Route::get('/ana/readings', [AnaController::class, 'readings'])->middleware('throttle:ana');
    Route::get('/account/profile', [AccountController::class, 'show']);
    Route::post('/account/profile', [AccountController::class, 'update']);
    Route::post('/account/password', [AccountController::class, 'password'])->middleware('throttle:6,1');
    Route::get('/account/notification-preferences', [AccountController::class, 'notificationPreferences']);
    Route::put('/account/notification-preferences', [AccountController::class, 'updateNotificationPreferences']);
    Route::get('/account/addresses', [AccountAddressController::class, 'index']);
    Route::post('/account/addresses', [AccountAddressController::class, 'store']);
    Route::put('/account/addresses/{id}', [AccountAddressController::class, 'update'])->whereNumber('id');
    Route::put('/account/addresses/{id}/primary', [AccountAddressController::class, 'makePrimary'])->whereNumber('id');
    Route::delete('/account/addresses/{id}', [AccountAddressController::class, 'destroy'])->whereNumber('id');
    Route::get('/account/avatar/{user}', [AccountController::class, 'avatar'])->name('account.avatar');
    Route::get('/files', [FileManagerController::class, 'index']);
    Route::post('/files', [FileManagerController::class, 'store']);
    Route::patch('/files', [FileManagerController::class, 'update']);
    Route::delete('/files', [FileManagerController::class, 'destroy']);
    Route::get('/proagro/operations', [ProagroOperationController::class, 'index']);
    Route::get('/proagro/opportunities', ProagroOpportunityController::class)
        ->middleware('throttle:sicar-opportunities');
    Route::get('/proagro/operations/area-validation', ProagroAreaValidationController::class)
        ->middleware('throttle:area-validation');
    Route::get('/proagro/portfolio-map', [ProagroOperationController::class, 'map']);
    Route::get('/proagro/operations/{id}/geometry', [ProagroOperationController::class, 'geometry']);
    Route::post('/proagro/operations', [ProagroOperationController::class, 'store'])->middleware('throttle:30,1');
    Route::patch('/proagro/operations', [ProagroOperationController::class, 'update']);
    Route::delete('/proagro/operations', [ProagroOperationController::class, 'destroy']);
    Route::match(['get', 'post'], '/proagro/search', [ProagroOperationController::class, 'search']);
    Route::get('/proagro/plot-crops', [ProagroPlotCropController::class, 'index']);
    Route::post('/proagro/plot-crops', [ProagroPlotCropController::class, 'store']);
    Route::get('/proagro/crop-context', ProagroCropContextController::class);
    Route::get('/proagro/productivity', [ProagroProductivityController::class, 'index']);
    Route::post('/proagro/productivity/declared', [ProagroProductivityController::class, 'store']);
    Route::get('/proagro/weather/forecast', [ProagroWeatherForecastController::class, 'show'])
        ->middleware('throttle:weather-forecast');
    Route::post('/proagro/weather/forecast', [ProagroWeatherForecastController::class, 'store'])
        ->middleware('throttle:weather-forecast');
    Route::get('/proagro/weather-monitor/schedules/{operation}', [WeatherMonitorScheduleController::class, 'show'])
        ->whereUuid('operation')->middleware('throttle:weather-monitor-read');
    Route::put('/proagro/weather-monitor/schedules/{operation}', [WeatherMonitorScheduleController::class, 'update'])
        ->whereUuid('operation')->middleware('throttle:weather-monitor-write');
    Route::prefix('/proagro/weather-monitor/jobs')->group(function (): void {
        Route::get('/', [WeatherMonitorController::class, 'index'])->middleware('throttle:weather-monitor-read');
        Route::post('/', [WeatherMonitorController::class, 'store'])->middleware('throttle:weather-monitor-write');
        Route::get('/{id}', [WeatherMonitorController::class, 'show'])->whereUuid('id')->middleware('throttle:weather-monitor-read');
        Route::post('/{id}/process', [WeatherMonitorController::class, 'process'])->whereUuid('id')->middleware('throttle:weather-monitor-write');
        Route::post('/{id}/retry', [WeatherMonitorController::class, 'retry'])->whereUuid('id')->middleware('throttle:weather-monitor-write');
    });
    Route::prefix('/proagro/climate-scan/jobs')->group(function (): void {
        Route::get('/', [ClimateScanController::class, 'index'])->middleware('throttle:climate-history-read');
        Route::post('/', [ClimateScanController::class, 'store'])->middleware('throttle:climate-history-write');
        Route::get('/{id}', [ClimateScanController::class, 'show'])->whereUuid('id')->middleware('throttle:climate-history-read');
        Route::post('/{id}/process', [ClimateScanController::class, 'process'])->whereUuid('id')->middleware('throttle:climate-history-write');
        Route::post('/{id}/retry', [ClimateScanController::class, 'retry'])->whereUuid('id')->middleware('throttle:climate-history-write');
        Route::get('/{id}/coverage', [ClimateScanController::class, 'coverage'])->whereUuid('id')->middleware('throttle:climate-history-read');
        Route::get('/{id}/findings', [ClimateScanController::class, 'findings'])->whereUuid('id')->middleware('throttle:climate-history-findings');
    });
    Route::post('/defesa-civil-rs', RsStationsController::class)->middleware('throttle:rs-stations');
    require __DIR__.DIRECTORY_SEPARATOR.'communications.php';
    require __DIR__.DIRECTORY_SEPARATOR.'official-weather-history.php';
    require __DIR__.DIRECTORY_SEPARATOR.'field-inspections.php';
    require __DIR__.DIRECTORY_SEPARATOR.'weather-occurrence-alerts.php';
    require __DIR__.DIRECTORY_SEPARATOR.'public-integrations.php';
    require __DIR__.DIRECTORY_SEPARATOR.'zarc-risks.php';
    require __DIR__.DIRECTORY_SEPARATOR.'restricted-weather.php';
    require __DIR__.DIRECTORY_SEPARATOR.'commercial-provider-readiness.php';
    require __DIR__.DIRECTORY_SEPARATOR.'satellite-yield-validation.php';
    require __DIR__.DIRECTORY_SEPARATOR.'inspection-signing.php';
    require __DIR__.DIRECTORY_SEPARATOR.'carbon-mrv.php';
    require __DIR__.DIRECTORY_SEPARATOR.'retention-preview.php';
});

Route::post('/support', SupportRequestController::class)
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class);
