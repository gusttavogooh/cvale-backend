<?php

namespace App\Models;

use Database\Factories\AccountAddressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'phone_number', 'street', 'city', 'state', 'country', 'zip_code', 'address_type', 'is_primary'])]
class AccountAddress extends Model
{
    /** @use HasFactory<AccountAddressFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'is_primary' => 'boolean',
        ];
    }
}
