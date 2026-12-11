<?php

namespace Database\Factories;

use App\Enums\EventRegistrationMode;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = rtrim(fake()->unique()->sentence(3), '.');
        $startsAt = Carbon::instance(fake()->dateTimeBetween('+1 week', '+3 months'));

        return [
            'organizer_id' => User::factory()->organizer(),
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
            'description' => fake()->paragraph(),
            'venue' => fake()->randomElement([
                'University Gymnasium',
                'Audio-Visual Room',
                'Covered Court',
                'Main Auditorium',
            ]),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(3),
            'registration_deadline' => $startsAt->copy()->subDay(),
            'max_participants' => fake()->randomElement([50, 100, 200, null]),
            'status' => EventStatus::Draft,
        ];
    }

    /**
     * Indicate that the event is waiting for approval.
     */
    public function pending(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => EventStatus::Pending,
            'submitted_at' => now(),
        ]);
    }

    /**
     * Indicate that the event has been approved and published.
     */
    public function published(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => EventStatus::Published,
            'submitted_at' => now()->subDay(),
            'approved_by' => User::factory()->admin(),
            'approved_at' => now(),
        ]);
    }

    /**
     * Indicate that the event was rejected by an administrator.
     */
    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => EventStatus::Rejected,
            'submitted_at' => now()->subDay(),
            'rejection_reason' => fake()->sentence(),
        ]);
    }

    /**
     * Indicate that the event accepts public signups without approval.
     */
    public function public(): static
    {
        return $this->state(fn (array $attributes) => [
            'registration_mode' => EventRegistrationMode::Public,
            'public_token' => Event::generatePublicToken(),
        ]);
    }

    /**
     * Indicate that public signups need organizer approval.
     */
    public function approval(): static
    {
        return $this->state(fn (array $attributes) => [
            'registration_mode' => EventRegistrationMode::Approval,
            'public_token' => Event::generatePublicToken(),
        ]);
    }
}
