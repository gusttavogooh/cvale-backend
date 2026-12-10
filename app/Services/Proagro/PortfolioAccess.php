<?php

namespace App\Services\Proagro;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class PortfolioAccess
{
    public function plotSnapshot(User $user, string $plotId): ?object
    {
        return DB::table('proagro_plots as plot')
            ->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
            ->where('plot.id', $plotId)
            ->where('operation.imported_by', $user->getKey())
            ->first(['plot.geometry_wkt']);
    }

    public function lockImporter(User $user): User
    {
        $owner = User::query()->lockForUpdate()->findOrFail($user->getKey());
        abort_unless($owner->isAccountReady() && $owner->role !== 'superadmin', 403, 'Perfil sem acesso à operação Proagro.');

        return $owner;
    }
}
