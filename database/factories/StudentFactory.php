<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Student>
 */
class StudentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->state(['role' => UserRole::Student]),
            'student_no' => fake()->unique()->numerify('20##-#####'),
            'department_id' => Department::factory(),
            'program' => fake()->randomElement(['BSIT', 'BSCS', 'BSBA']),
            'year_level' => fake()->numberBetween(1, 4),
        ];
    }

    /**
     * Attach the student profile to an existing user.
     */
    public function forUser(User $user): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => $user->id,
        ]);
    }
}
