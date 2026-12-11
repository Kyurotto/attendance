<?php

namespace App\Console\Commands;

use App\Enums\EventStatus;
use App\Enums\RegistrationStatus;
use App\Models\Registration;
use App\Notifications\EventReminder;
use Illuminate\Console\Command;

class SendEventReminders extends Command
{
    protected $signature = 'events:send-reminders {--hours=24 : How far ahead to look for upcoming events}';

    protected $description = 'Queue reminder emails for attendees of events starting soon.';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));

        $registrations = Registration::query()
            ->with(['event', 'user'])
            ->whereNull('reminder_sent_at')
            ->where('status', RegistrationStatus::Registered->value)
            ->whereHas('event', function ($query) use ($hours): void {
                $query->where('status', EventStatus::Published->value)
                    ->whereBetween('starts_at', [now(), now()->addHours($hours)]);
            })
            ->get();

        foreach ($registrations as $registration) {
            $registration->user->notify(new EventReminder($registration));

            $registration->forceFill(['reminder_sent_at' => now()])->save();
        }

        $this->info("Queued {$registrations->count()} event reminder(s).");

        return self::SUCCESS;
    }
}
