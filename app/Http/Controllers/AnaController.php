<?php

namespace App\Http\Controllers;

use App\Services\AnaProviderException;
use App\Services\AnaTelemetry;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnaController extends Controller
{
    public function stations(Request $request, AnaTelemetry $ana): JsonResponse
    {
        if (! AnaTelemetry::enabled()) {
            return $this->response(['message' => 'A consulta ANA está disponível apenas em desenvolvimento local quando habilitada.'], 503);
        }
        if ($request->getQueryString() !== null) {
            return $this->response(['message' => 'O catálogo ANA não aceita filtros ou dados de clientes.'], 400);
        }

        return $this->consult(fn (): array => $ana->catalog());
    }

    public function readings(Request $request, AnaTelemetry $ana): JsonResponse
    {
        if (! AnaTelemetry::enabled()) {
            return $this->response(['message' => 'A consulta ANA está disponível apenas em desenvolvimento local quando habilitada.'], 503);
        }
        $selection = $this->selection($request);
        if ($selection === null) {
            return $this->response(['message' => 'Informe uma estação válida e um período de até 31 dias.'], 400);
        }

        return $this->consult(fn (): array => $ana->readings($selection));
    }

    private function selection(Request $request): ?array
    {
        $keys = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING', '')) as $part) {
            if ($part === '') {
                continue;
            }
            $encoded = explode('=', $part, 2)[0];
            if (preg_match('/%(?![0-9a-f]{2})/i', $encoded)) {
                return null;
            }
            $key = urldecode($encoded);
            if (! in_array($key, ['code', 'start', 'end'], true) || isset($keys[$key])) {
                return null;
            }
            $keys[$key] = true;
        }

        $code = $request->query('code');
        $start = $request->query('start');
        $end = $request->query('end');
        if (! is_string($code) || ! preg_match('/\A[0-9]{8}\z/', $code)
            || ! is_string($start) || ! is_string($end)) {
            return null;
        }
        $from = $this->date($start);
        $to = $this->date($end);
        if ($from === null || $to === null || $to < $from || $to->getTimestamp() - $from->getTimestamp() > 30 * 86400) {
            return null;
        }

        return ['code' => $code, 'start' => $start, 'end' => $end];
    }

    private function date(string $value): ?DateTimeImmutable
    {
        if (! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)
            || (int) substr($value, 0, 4) < 1900 || (int) substr($value, 0, 4) > 2100) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private function consult(callable $fetch): JsonResponse
    {
        try {
            return $this->response($fetch());
        } catch (AnaProviderException $error) {
            return $this->response(['message' => $error->getMessage()], 503)
                ->header('Retry-After', (string) $error->retryAfterSeconds);
        }
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
