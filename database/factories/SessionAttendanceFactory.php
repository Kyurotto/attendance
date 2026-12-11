<?php

namespace Database\Factories;

use App\Models\EventSession;
use App\Models\Registration;
use App\Models\SessionAttendance;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<SessionAttendance>
 */
class SessionAttendanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_session_id' => EventSession::factory(),
            'registration_id' => Registration::factory(),
            'checked_in_at' => Carbon::now(),
            'checked_in_by' => User::factory()->officer(),
            'check_in_method' => 'manual',
            'notes' => null,
        ];
    }
}
