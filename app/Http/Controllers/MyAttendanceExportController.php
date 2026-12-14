<?php

namespace App\Http\Controllers;

use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MyAttendanceExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        $from = $request->date('from');
        $to = $request->date('to');
        $search = trim((string) $request->query('q', ''));
        $attendanceState = (string) $request->query('attendance', '');

        $registrations = Registration::query()
            ->where('user_id', Auth::id())
            ->with(['event', 'attendanceEntries', 'sessionAttendance.session'])
            ->whereHas('event', fn ($query) => $query
                ->when($search !== '', fn ($eventQuery) => $eventQuery->where('title', 'like', '%'.$search.'%')))
            ->when($attendanceState === 'timed_in', fn ($query) => $query->whereNotNull('checked_in_at')->whereNull('checked_out_at'))
            ->when($attendanceState === 'timed_out', fn ($query) => $query->whereNotNull('checked_out_at'))
            ->when($attendanceState === 'not_timed_in', fn ($query) => $query->whereNull('checked_in_at'))
            ->when($from, fn ($query) => $query->whereDate('registered_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('registered_at', '<=', $to))
            ->orderByDesc('registered_at')
            ->get();

        $filename = 'my-attendance-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($registrations): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'Event',
                'Event date',
                'Venue',
                'Status',
                'Registered at',
                'Morning in',
                'Morning out',
                'Afternoon in',
                'Afternoon out',
                'Method',
                'Session',
                'Session time in',
                'Session time out',
            ]);

            foreach ($registrations as $registration) {
                $sessions = $registration->sessionAttendance->sortBy(fn ($a) => $a->session?->starts_at)->values();
                $entries = $registration->attendanceEntries->keyBy('period');
                $morningEntry = $entries->get('morning');
                $afternoonEntry = $entries->get('afternoon');

                if ($sessions->isEmpty()) {
                    fputcsv($handle, [
                        $registration->event->title,
                        $registration->event->starts_at?->toDateTimeString(),
                        $registration->event->venue,
                        $registration->status->label(),
                        $registration->registered_at?->toDateTimeString(),
                        $morningEntry?->timed_in_at?->toDateTimeString(),
                        $morningEntry?->timed_out_at?->toDateTimeString(),
                        $afternoonEntry?->timed_in_at?->toDateTimeString(),
                        $afternoonEntry?->timed_out_at?->toDateTimeString(),
                        $registration->check_in_method,
                        '',
                        '',
                        '',
                    ]);

                    continue;
                }

                foreach ($sessions as $attendance) {
                    fputcsv($handle, [
                        $registration->event->title,
                        $registration->event->starts_at?->toDateTimeString(),
                        $registration->event->venue,
                        $registration->status->label(),
                        $registration->registered_at?->toDateTimeString(),
                        $morningEntry?->timed_in_at?->toDateTimeString(),
                        $morningEntry?->timed_out_at?->toDateTimeString(),
                        $afternoonEntry?->timed_in_at?->toDateTimeString(),
                        $afternoonEntry?->timed_out_at?->toDateTimeString(),
                        $registration->check_in_method,
                        $attendance->session?->title,
                        $attendance->checked_in_at?->toDateTimeString(),
                        $attendance->checked_out_at?->toDateTimeString(),
                    ]);
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
