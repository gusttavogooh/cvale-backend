<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cvale:make-superadmin {email}')]
#[Description('Promove um usuário existente e verificado a superadministrador.')]
class CreateSuperadmin extends Command
{
    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();
        if (! $user || ! $user->hasVerifiedEmail() || $user->member_status !== 'active') {
            $this->error('Usuário inexistente, inativo ou com e-mail não confirmado.');

            return self::FAILURE;
        }

        $user->forceFill(['role' => 'superadmin', 'approval_status' => 'approved', 'approved_at' => now()])->save();
        $this->info('Usuário aprovado como superadministrador.');

        return self::SUCCESS;
    }
}
