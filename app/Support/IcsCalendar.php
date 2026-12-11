<?php

namespace App\Support;

use App\Models\Event;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Renders events as an RFC 5545 iCalendar (ICS) document.
 *
 * Times are always written in UTC so the file works without a VTIMEZONE
 * block in every calendar client, and every content line is folded at 75
 * octets as the specification requires.
 */
final class IcsCalendar
{
    /**
     * The product identifier written to the header of every calendar.
     */
    private const PRODID = '-//EventSync//Campus Events//EN';

    /**
     * The number of octets written before a line is folded.
     *
     * Kept below 75 so the folding space itself still fits the limit and
     * multibyte characters are never split.
     */
    private const FOLD_WIDTH = 73;

    /**
     * Render the given events as an iCalendar document with CRLF line endings.
     *
     * @param  Collection<int, Event>  $events
     */
    public function build(Collection $events, string $name): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:'.self::PRODID,
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$this->escape($name),
        ];

        foreach ($events as $event) {
            array_push($lines, ...$this->eventLines($event));
        }

        $lines[] = 'END:VCALENDAR';

        $document = array_map($this->fold(...), $lines);

        return implode("\r\n", $document)."\r\n";
    }

    /**
     * The content lines for a single event.
     *
     * @return array<int, string>
     */
    private function eventLines(Event $event): array
    {
        $startsAt = $event->starts_at->copy()->utc();
        $endsAt = ($event->ends_at?->copy() ?? $event->starts_at->copy()->addHour())->utc();

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            $endsAt = $startsAt->copy()->addHour();
        }

        $description = $event->description === null ? '' : $event->description."\n\n";
        $description .= 'Organized by '.$event->organizer->name.'.';

        return [
            'BEGIN:VEVENT',
            'UID:'.$this->uid($event),
            'DTSTAMP:'.$this->stamp(Carbon::now()),
            'DTSTART:'.$this->stamp($startsAt),
            'DTEND:'.$this->stamp($endsAt),
            'SUMMARY:'.$this->escape($event->title),
            'DESCRIPTION:'.$this->escape($description),
            'LOCATION:'.$this->escape($event->venue),
            'URL:'.$this->escape(route('events.show', $event)),
            'STATUS:CONFIRMED',
            'TRANSP:OPAQUE',
            'END:VEVENT',
        ];
    }

    /**
     * A stable identifier so calendar clients update instead of duplicating.
     */
    private function uid(Event $event): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return 'event-'.$event->id.'@'.(is_string($host) && $host !== '' ? $host : 'eventsync.local');
    }

    /**
     * Format a moment as the UTC timestamp used by DTSTART, DTEND and DTSTAMP.
     */
    private function stamp(CarbonInterface $moment): string
    {
        return $moment->utc()->format('Ymd\THis').'Z';
    }

    /**
     * Escape a text value as described by RFC 5545 section 3.3.11.
     */
    private function escape(string $value): string
    {
        return str_replace(
            ['\\', "\r\n", "\n", "\r", ';', ','],
            ['\\\\', '\\n', '\\n', '\\n', '\;', '\,'],
            $value,
        );
    }

    /**
     * Fold a content line so no physical line exceeds 75 octets.
     */
    private function fold(string $line): string
    {
        $folded = '';

        while ($line !== '') {
            $chunk = mb_strcut($line, 0, self::FOLD_WIDTH, 'UTF-8');

            if ($chunk === '') {
                break;
            }

            $folded .= $folded === '' ? $chunk : "\r\n ".$chunk;
            $line = substr($line, strlen($chunk));
        }

        return $folded;
    }
}
