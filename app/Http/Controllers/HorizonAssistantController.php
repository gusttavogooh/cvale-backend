<?php

namespace App\Http\Controllers;

use App\Services\Assistant\HorizonAssistant;
use App\Services\Assistant\OpenAi;
use App\Services\Assistant\ToolConsent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HorizonAssistantController extends Controller
{
    public function index(Request $request, HorizonAssistant $assistant): JsonResponse
    {
        $input = $request->validate([
            'endpoint' => ['required', 'in:configuration,tool-scope,conversations,conversation,admin-analysis,admin-conversation'],
            'conversationId' => ['required_if:endpoint,conversation,admin-conversation', 'uuid'],
            'offset' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
        ]);

        return response()->json($assistant->read($request->user(), [...$input, 'offset' => (int) ($input['offset'] ?? 0)]))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, HorizonAssistant $assistant): JsonResponse|StreamedResponse
    {
        abort_if(strlen($request->getContent()) > 3 * 1024 * 1024, 413, 'A mensagem excede o limite permitido.');
        $input = $request->validate([
            'endpoint' => ['required', 'in:create,message'],
            'conversationId' => ['required_if:endpoint,message', 'uuid'],
            'content' => ['required_if:endpoint,message', 'string', 'max:10000'],
            'imageBase64' => ['sometimes', 'string', 'max:2800000'],
            'pageKey' => ['sometimes', 'nullable', 'string', 'max:100'],
            'toolConsent' => ['sometimes', 'nullable', 'array:consent,plotId,from,to,tools'],
        ]);
        if ($input['endpoint'] === 'create') {
            return response()->json($assistant->create($request->user()))->header('Cache-Control', 'private, no-store');
        }
        $consent = ToolConsent::fromInput($input['toolConsent'] ?? null);
        $content = $assistant->message($request->user(), $input['conversationId'], trim($input['content']), $input['imageBase64'] ?? null, $consent);

        return response()->stream(function () use ($content): void {
            echo 'data: '.json_encode(['content' => $content], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n";
            echo "data: [DONE]\n\n";
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'private, no-store', 'X-Accel-Buffering' => 'no']);
    }

    public function update(Request $request, HorizonAssistant $assistant): JsonResponse
    {
        $input = $request->validate(['conversationId' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:120']]);

        return response()->json($assistant->rename($request->user(), $input['conversationId'], trim($input['title'])))
            ->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, HorizonAssistant $assistant): JsonResponse
    {
        $input = $request->validate(['conversationId' => ['required', 'uuid']]);

        return response()->json($assistant->delete($request->user(), $input['conversationId']))->header('Cache-Control', 'private, no-store');
    }

    public function voice(Request $request, OpenAi $openAi, HorizonAssistant $assistant): JsonResponse
    {
        $input = $request->validate(['audio' => ['required', 'file', 'max:10240', 'mimetypes:audio/webm,video/webm,audio/mp4,video/mp4,audio/mpeg,audio/wav,audio/x-wav,audio/ogg,application/ogg']]);
        $text = $openAi->transcribe($input['audio']);
        $assistant->ready($request->user());

        return response()->json(['text' => $text])->header('Cache-Control', 'private, no-store');
    }

    public function tts(Request $request, OpenAi $openAi, HorizonAssistant $assistant): Response
    {
        $input = $request->validate(['text' => ['required', 'string', 'max:1000']]);
        $audio = $openAi->speech(trim($input['text']));
        $assistant->ready($request->user());

        return response($audio)->withHeaders(['Content-Type' => 'audio/mpeg', 'Cache-Control' => 'private, no-store']);
    }
}
