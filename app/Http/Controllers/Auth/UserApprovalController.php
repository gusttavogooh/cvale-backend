<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserApprovalController extends Controller
{
    public function update(Request $request, string $id): JsonResponse
    {
        $status = $request->input('approvalStatus');
        if (! is_string($status) || ! in_array($status, ['pending', 'approved', 'rejected'], true)) {
            return response()->json(['message' => 'approvalStatus deve ser um de: pending, approved, rejected'], 400);
        }

        $user = User::findOrFail($id);
        $approved = $status === 'approved';
        $user->forceFill([
            'approval_status' => $status,
            'approved_at' => $approved ? now() : null,
            'approved_by' => $approved ? $request->user()->getKey() : null,
        ])->save();

        return response()->json(['profile' => [
            'id' => (string) $user->getKey(),
            'approvalStatus' => $user->approval_status,
            'approvedAt' => $user->approved_at?->toISOString(),
        ]]);
    }
}
