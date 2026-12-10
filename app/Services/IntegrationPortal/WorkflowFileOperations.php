<?php

namespace App\Services\IntegrationPortal;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\ProagroOperationController;
use App\Models\User;
use App\Services\Proagro\Portfolio;
use App\Services\Proagro\Spreadsheet;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;

class WorkflowFileOperations
{
    public const FIELDS = [
        'file_content' => ['fileId'],
        'portfolio_validate_spreadsheet' => ['fileId'],
        'portfolio_import_spreadsheet' => ['fileId'],
    ];

    private const IMPORT = 'portfolio_import_spreadsheet';

    public function __construct(
        private readonly WorkflowFiles $files,
        private readonly ProagroOperationController $operations,
        private readonly Portfolio $portfolio,
        private readonly Spreadsheet $spreadsheet,
        private readonly ThrottleRequests $throttle,
    ) {}

    public static function valid(array $node): bool
    {
        $config = $node['config'];
        $parameters = $config['parameters'] ?? [];
        $bindings = $config['bindings'] ?? [];
        $id = $parameters['fileId'] ?? null;

        return is_array($parameters) && is_array($bindings)
            && array_diff(array_keys($parameters), ['fileId']) === []
            && ($id === null || (is_string($id) && Str::isUuid($id)))
            && ($id !== null || isset($bindings['fileId']))
            && (! array_key_exists('approvedOperation', $config)
                || ($node['type'] === self::IMPORT && $config['approvedOperation'] === self::IMPORT));
    }

    public function execute(array $node, array $parameters, string $owner, string $trigger): array
    {
        $type = $node['type'];
        $actor = User::find($owner);
        if (! $actor || ! $actor->isAccountReady() || ! in_array($actor->role, User::INTEGRATION_PORTAL_ROLES, true)) {
            throw new IntegrationException('Conta indisponível.', 403);
        }
        if ($type === self::IMPORT && (($node['config']['approvedOperation'] ?? null) !== self::IMPORT || $trigger === 'replay')) {
            throw new IntegrationException('Importação bloqueada. Autorize esta etapa e inicie uma nova execução.', 403);
        }
        if ($type !== 'file_content' && ! in_array($actor->role, User::OPERATIONAL_ROLES, true)) {
            throw new IntegrationException('Perfil sem acesso à operação Proagro.', 403);
        }
        $id = $parameters['fileId'] ?? '';
        if (! Str::isUuid($id)) {
            throw new IntegrationException('Informe um UUID de arquivo válido.', 422);
        }

        if ($type === 'file_content') {
            $file = $this->files->find($actor, $id);
            $this->files->path($file);

            return ['file' => ['id' => $file->id, 'name' => $file->name, 'mime' => $file->mime, 'size' => $file->size]];
        }

        $request = Request::create('/api/proagro/operations', 'POST', [
            'mode' => $type === self::IMPORT ? 'import' : 'validate',
        ]);
        $request->setUserResolver(fn (): User => $actor);
        $response = $this->throttle->handle($request, function (Request $request) use ($actor, $id) {
            $request->files->set('file', $this->files->asUpload($actor, $id));

            return $this->operations->store($request, $this->spreadsheet, $this->portfolio);
        }, 30, 1);
        $data = $response->getData(true);
        if ($response->getStatusCode() >= 400) {
            throw new IntegrationException($data['message'] ?? 'Não foi possível processar a planilha.', $response->getStatusCode());
        }

        return $data;
    }
}
