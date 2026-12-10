<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Fire\PhotoReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class FirePhotoReportController extends Controller
{
    public function index(Request $request, PhotoReports $reports): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $this->keys($request->query(), ['north', 'south', 'east', 'west', 'limit']);
        $data = $request->validate([
            'north' => ['required', 'numeric', 'between:-90,90'],
            'south' => ['required', 'numeric', 'between:-90,90'],
            'east' => ['required', 'numeric', 'between:-180,180'],
            'west' => ['required', 'numeric', 'between:-180,180'],
            'limit' => ['sometimes', 'integer', 'between:1,300'],
        ]);
        if ((float) $data['south'] > (float) $data['north']) {
            throw ValidationException::withMessages(['north' => 'O limite norte precisa estar ao norte do limite sul.']);
        }

        return response()->json($reports->listing($user, $data))->header('Cache-Control', 'private, no-store');
    }

    private function keys(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'A solicitação contém campos não permitidos.']);
        }
    }
}
