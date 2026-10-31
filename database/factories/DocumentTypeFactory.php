<?php

namespace Database\Factories;

use App\Models\DocumentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentType>
 */
class DocumentTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true),
            'category' => fake()->randomElement([
                'Legal',
                'Keselamatan',
                'Sertifikasi',
            ]),
            'description' => fake()->optional()->sentence(),
            'requires_expiry' => false,
            'is_active' => true,
        ];
    }

    public function requiresExpiry(): static
    {
        return $this->state(fn (): array => [
            'requires_expiry' => true,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => [
            'is_active' => false,
        ]);
    }
}
