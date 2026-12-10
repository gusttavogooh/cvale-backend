<?php

namespace App\Http\Controllers\Communications;

use App\Http\Requests\Communications\CreateInviteRequest;
use App\Http\Requests\Communications\UpdateInviteRequest;
use App\Services\Communications\Invites;
use App\Services\Communications\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InviteController extends Controller
{
    public function index(Request $request, Store $store): JsonResponse
    {
        return $this->respond(fn (): array => ['invites' => $store->invites($request->user())]);
    }

    public function store(CreateInviteRequest $request, Invites $invites): JsonResponse
    {
        return $this->respond(fn (): array => $invites->create($request->user(), $request->validated()));
    }

    public function update(UpdateInviteRequest $request, Invites $invites, string $id): JsonResponse
    {
        return $this->respond(fn (): array => $invites->update($request->user(), $id, $request->validated('action')));
    }
}
