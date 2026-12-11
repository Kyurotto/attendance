<?php

namespace Database\Factories;

use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Registration>
 */
class RegistrationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory()->published(),
            'user_id' => User::factory()->student(),
            'status' => RegistrationStatus::Registered,
            'registered_at' => Carbon::now()->subHour(),
        ];
    }

    /**
     * Indicate that the attendee has been checked in.
     */
    public function checkedIn(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RegistrationStatus::CheckedIn,
            'checked_in_at' => Carbon::now(),
            'checked_in_by' => User::factory()->officer(),
            'check_in_method' => 'manual',
        ]);
    }

    /**
     * Indicate that the attendee is on the waitlist.
     */
    public function waitlisted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RegistrationStatus::Waitlisted,
        ]);
    }

    /**
     * Indicate that the attendee has withdrawn.
     */
    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RegistrationStatus::Cancelled,
        ]);
    }

    /**
     * Indicate that a public signup is waiting for approval.
     */
    public function pending(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RegistrationStatus::Pending,
        ]);
    }

    /**
     * Indicate that a public signup was rejected.
     */
    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RegistrationStatus::Rejected,
        ]);
    }
}
