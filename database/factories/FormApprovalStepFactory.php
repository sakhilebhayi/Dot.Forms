<?php

namespace Database\Factories;

use App\Models\FormApprovalStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FormApprovalStep>
 */
class FormApprovalStepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'position' => 1,
            'label' => fake()->randomElement(['Line manager', 'Finance', 'Owner']),
            'approver_ids' => [],
        ];
    }
}
