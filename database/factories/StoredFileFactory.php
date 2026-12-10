<?php

namespace Database\Factories;

use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StoredFile>
 */
class StoredFileFactory extends Factory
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
            'owner_id' => null,
            'name' => fake()->word().'.txt',
            'type' => 'file',
            'size' => 0,
            'tags' => [],
            'source' => 'upload',
        ];
    }
}
