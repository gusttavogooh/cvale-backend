<?php

namespace App\Http\Controllers;

use App\Models\IntegrationWebhook;
use App\Models\IntegrationWorkflow;
use App\Models\IntegrationWorkflowRun;
use App\Services\IntegrationPortal\WorkflowGraph;
use App\Services\IntegrationPortal\WorkflowRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IntegrationPortalWorkflowController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $workflows = IntegrationWorkflow::query()
            ->with(['webhook:id,name', 'latestRun'])
            ->where('user_id', $userId)->latest()->get();
        $runsQuery = IntegrationWorkflowRun::query()->where('user_id', $userId);
        $since = now()->subDay();
        $runs24h = (clone $runsQuery)->where('started_at', '>=', $since)->count();
        $successful24h = (clone $runsQuery)->where('started_at', '>=', $since)->where('status', 'success')->count();

        return response()->json([
            'summary' => [
                'active' => $workflows->where('active', true)->count(),
                'runs24h' => $runs24h,
                'failed24h' => (clone $runsQuery)->where('started_at', '>=', $since)->where('status', 'failed')->count(),
                'successRate24h' => $runs24h ? round($successful24h * 100 / $runs24h, 2) : 0.0,
            ],
            'workflows' => $workflows->map(fn (IntegrationWorkflow $workflow): array => $this->serializeWorkflow($workflow)),
            'runs' => $runsQuery->with('workflow:id,name')->latest('started_at')->limit(30)->get()
                ->map(fn (IntegrationWorkflowRun $run): array => $this->serializeRun($run)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);
        $workflow = IntegrationWorkflow::query()->create([
            ...$this->databasePayload($request, $data),
            'user_id' => $request->user()->id,
            'version' => 1,
        ]);

        return response()->json(['workflow' => $this->serializeWorkflow($workflow->load('webhook:id,name'))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $workflow = $this->ownedWorkflow($request, $id);
        $data = $this->validatePayload($request, true);
        $payload = $this->databasePayload($request, $data);
        if (collect(array_keys($payload))->contains(fn (string $key): bool => $key !== 'active')) {
            $payload['version'] = $workflow->version + 1;
        }
        $workflow->fill($payload)->save();

        return response()->json(['workflow' => $this->serializeWorkflow($workflow->load('webhook:id,name'))]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $workflow = $this->ownedWorkflow($request, $id);
        $payload = $this->serializeWorkflow($workflow);
        $workflow->delete();

        return response()->json(['workflow' => $payload]);
    }

    public function execute(Request $request, string $id, WorkflowRunner $runner): JsonResponse
    {
        $workflow = $this->ownedWorkflow($request, $id);
        if (! $workflow->active) {
            return response()->json(['message' => 'Ative o workflow antes de executar.'], 409);
        }
        $data = $request->validate([
            'input' => ['sometimes', 'array', 'max:50'],
        ]);
        $run = $runner->execute($workflow, $data['input'] ?? [], 'manual');

        return response()->json(['run' => $this->serializeRun($run)]);
    }

    public function executeApi(Request $request, string $id, WorkflowRunner $runner): JsonResponse
    {
        $workflow = IntegrationWorkflow::query()
            ->where('user_id', $request->user()->id)
            ->where('trigger_type', 'api')
            ->findOrFail($id);
        if (! $workflow->active) {
            return response()->json(['message' => 'O workflow está pausado.'], 409);
        }
        $data = $request->validate([
            'input' => ['sometimes', 'array', 'max:50'],
        ]);
        $run = $runner->execute($workflow, $data['input'] ?? [], 'api');

        return response()->json(['run' => $this->serializeRun($run)]);
    }

    public function replay(Request $request, string $id, WorkflowRunner $runner): JsonResponse
    {
        $original = IntegrationWorkflowRun::query()->with('workflow')
            ->where('user_id', $request->user()->id)->findOrFail($id);
        if (! $original->workflow->active) {
            return response()->json(['message' => 'Ative o workflow antes de repetir a execução.'], 409);
        }
        $run = $runner->execute($original->workflow, $original->input, 'replay', $original->id);

        return response()->json(['run' => $this->serializeRun($run)]);
    }

    private function validatePayload(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'triggerType' => [$required, Rule::in(['manual', 'api'])],
            'webhookId' => ['sometimes', 'nullable', 'uuid'],
            'active' => ['sometimes', 'boolean'],
            'canvas' => ['sometimes', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($error = WorkflowGraph::validationError($value)) {
                    $fail($error);
                }
            }],
        ]);
    }

    private function databasePayload(Request $request, array $data): array
    {
        $payload = [];
        foreach (['name', 'description', 'active', 'canvas'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        if (isset($payload['canvas']['nodes'])) {
            foreach ($payload['canvas']['nodes'] as &$node) {
                if ($node['type'] === 'output' && isset($node['config']['bindings']['result'])) {
                    $node['config']['bindings']['result']['path'] ??= '';
                }
            }
            unset($node);
        }
        if (array_key_exists('triggerType', $data)) {
            $payload['trigger_type'] = $data['triggerType'];
        }
        if (array_key_exists('webhookId', $data)) {
            $payload['webhook_id'] = $this->ownedWebhookId($request, $data['webhookId']);
        }

        return $payload;
    }

    private function ownedWebhookId(Request $request, ?string $id): ?string
    {
        if ($id === null) {
            return null;
        }
        if (! IntegrationWebhook::query()->where('user_id', $request->user()->id)->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['webhookId' => 'Selecione um webhook pertencente a este workspace.']);
        }

        return $id;
    }

    private function ownedWorkflow(Request $request, string $id): IntegrationWorkflow
    {
        return IntegrationWorkflow::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function serializeWorkflow(IntegrationWorkflow $workflow): array
    {
        return [
            'id' => $workflow->id,
            'name' => $workflow->name,
            'description' => $workflow->description,
            'triggerType' => $workflow->trigger_type,
            'webhookId' => $workflow->webhook_id,
            'webhookName' => $workflow->webhook?->name,
            'active' => $workflow->active,
            'version' => $workflow->version,
            'canvas' => WorkflowGraph::for($workflow),
            'lastRunStatus' => $workflow->last_run_status,
            'lastRunDurationMs' => $workflow->last_run_duration_ms,
            'lastRunAt' => $workflow->last_run_at?->toISOString(),
            'createdAt' => $workflow->created_at?->toISOString(),
            'updatedAt' => $workflow->updated_at?->toISOString(),
        ];
    }

    private function serializeRun(IntegrationWorkflowRun $run): array
    {
        return [
            'id' => $run->id,
            'workflowId' => $run->workflow_id,
            'workflowName' => $run->workflow?->name,
            'replayOfId' => $run->replay_of_id,
            'correlationId' => $run->correlation_id,
            'triggerType' => $run->trigger_type,
            'status' => $run->status,
            'input' => $run->input,
            'output' => $run->output,
            'steps' => $run->steps,
            'durationMs' => $run->duration_ms,
            'startedAt' => $run->started_at?->toISOString(),
            'finishedAt' => $run->finished_at?->toISOString(),
        ];
    }
}
