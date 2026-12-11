<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\EventSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<EventSession>
 */
class EventSessionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startsAt = Carbon::instance(fake()->dateTimeBetween('+1 week', '+3 months'));

        return [
            'event_id' => Event::factory()->published(),
            'title' => fake()->randomElement([
                'Opening keynote',
                'Workshop A',
                'Workshop B',
                'Panel discussion',
                'Closing ceremony',
            ]),
            'venue' => fake()->randomElement(['Main Auditorium', 'Room 204', null]),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(2),
            'is_required' => true,
            'sort_order' => 0,
        ];
    }

    /**
     * Indicate that the session is optional for certificate eligibility.
     */
    public function optional(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_required' => false,
        ]);
    }
}
