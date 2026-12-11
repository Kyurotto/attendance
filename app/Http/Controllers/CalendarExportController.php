<?php

namespace App\Http\Controllers;

use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use App\Support\IcsCalendar;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CalendarExportController extends Controller
{
    /**
     * Download every published event that has not finished yet.
     */
    public function all(IcsCalendar $calendar): StreamedResponse
    {
        $events = Event::query()
            ->published()
            ->notEnded()
            ->with('organizer')
            ->orderBy('starts_at')
            ->get();

        return $this->download($calendar, $events, 'events-'.now()->format('Y-m-d'), __('Upcoming events'));
    }

    /**
     * Download a single event as a calendar file.
     */
    public function event(Event $event, IcsCalendar $calendar): StreamedResponse
    {
        abort_unless($event->isVisibleTo(Auth::user()), 404);

        $event->loadMissing('organizer');

        return $this->download($calendar, collect([$event]), $event->slug, $event->title);
    }

    /**
     * Download the events behind the current user's registrations.
     */
    public function registrations(IcsCalendar $calendar): StreamedResponse
    {
        $events = Registration::query()
            ->where('user_id', Auth::id())
            ->whereIn('status', [
                RegistrationStatus::Registered,
                RegistrationStatus::CheckedIn,
                RegistrationStatus::Waitlisted,
            ])
            ->with('event.organizer')
            ->get()
            ->map(fn (Registration $registration): Event => $registration->event)
            ->unique(fn (Event $event): int => $event->id)
            ->sortBy(fn (Event $event) => $event->starts_at)
            ->values();

        return $this->download($calendar, $events, 'my-events-'.now()->format('Y-m-d'), __('My event registrations'));
    }

    /**
     * Stream the rendered calendar as an .ics download.
     *
     * @param  Collection<int, Event>  $events
     */
    private function download(IcsCalendar $calendar, Collection $events, string $filename, string $name): StreamedResponse
    {
        $body = $calendar->build($events, $name);

        return response()->streamDownload(function () use ($body): void {
            echo $body;
        }, $filename.'.ics', [
            'Content-Type' => 'text/calendar; charset=UTF-8',
        ]);
    }
}
