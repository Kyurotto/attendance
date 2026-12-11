<?php

namespace Database\Factories;

use App\Models\EventFeedback;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EventFeedback>
 */
class EventFeedbackFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'registration_id' => Registration::factory()->checkedIn(),
            'rating' => fake()->numberBetween(EventFeedback::MIN_RATING, EventFeedback::MAX_RATING),
            'comment' => fake()->optional()->sentence(),
        ];
    }
}
