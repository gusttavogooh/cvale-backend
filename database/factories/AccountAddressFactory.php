<?php

namespace Database\Factories;

use App\Models\AccountAddress;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AccountAddress>
 */
class AccountAddressFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->name(),
            'phone_number' => '+5544999999999',
            'street' => fake()->streetAddress(),
            'city' => fake()->city(),
            'state' => 'PR',
            'country' => 'Brasil',
            'zip_code' => '87000-000',
            'address_type' => 'Home',
            'is_primary' => false,
        ];
    }
}
