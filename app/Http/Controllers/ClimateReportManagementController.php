<?php

namespace App\Http\Controllers;

use App\Services\Weather\ClimateReportManagement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClimateReportManagementController extends Controller
{
    public function __invoke(Request $request, ClimateReportManagement $reports): JsonResponse
    {
        if ($request->getContent() !== '' || array_diff(array_keys($request->query()), ['page', 'pageSize', 'issuedFrom', 'issuedTo', 'pdfStatus']) !== []) {
            throw ValidationException::withMessages(['query' => 'Use somente os filtros e a paginação documentados, sem corpo na consulta.']);
        }
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'pageSize' => ['sometimes', 'integer', 'between:1,100'],
            'issuedFrom' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:today'],
            'issuedTo' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:today'],
            'pdfStatus' => ['sometimes', Rule::in(ClimateReportManagement::PDF_STATUSES)],
        ]);
        if (isset($input['issuedFrom'], $input['issuedTo']) && $input['issuedFrom'] > $input['issuedTo']) {
            throw ValidationException::withMessages(['issuedTo' => 'A data final de registro deve ser igual ou posterior à inicial.']);
        }

        return response()->json($reports->overview($request->user(), $input))->header('Cache-Control', 'private, no-store');
    }
}
