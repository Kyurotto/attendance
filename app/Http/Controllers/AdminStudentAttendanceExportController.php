<?php

namespace App\Http\Controllers;

use App\Models\Registration;
use App\Models\Student;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminStudentAttendanceExportController extends Controller
{
    public function __invoke(Request $request, Student $student): StreamedResponse
    {
        $from = $request->date('from');
        $to = $request->date('to');
        $search = trim((string) $request->query('q', ''));
        $attendanceState = (string) $request->query('attendance', '');
        $academicYearId = $request->integer('year') ?: null;

        $registrations = Registration::query()
            ->where('user_id', $student->user_id)
            ->with(['event.academicYear', 'sessionAttendance.session'])
            ->whereHas('event', fn ($query) => $query
                ->when($search !== '', fn ($eventQuery) => $eventQuery->where('title', 'like', '%'.$search.'%'))
                ->when($academicYearId !== null, fn ($eventQuery) => $eventQuery->where('academic_year_id', $academicYearId)))
            ->when($attendanceState === 'timed_in', fn ($query) => $query->whereNotNull('checked_in_at')->whereNull('checked_out_at'))
            ->when($attendanceState === 'timed_out', fn ($query) => $query->whereNotNull('checked_out_at'))
            ->when($attendanceState === 'not_timed_in', fn ($query) => $query->whereNull('checked_in_at'))
            ->when($from, fn ($query) => $query->whereDate('registered_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('registered_at', '<=', $to))
            ->orderByDesc('registered_at')
            ->get();

        $filename = 'student-attendance-'.$student->student_no.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($registrations, $student): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'Student no',
                'Student name',
                'Event',
                'Event date',
                'Venue',
                'Status',
                'Registered at',
                'Time in',
                'Time out',
                'Method',
                'Session',
                'Session time in',
                'Session time out',
                'Academic year',
            ]);

            foreach ($registrations as $registration) {
                $sessions = $registration->sessionAttendance->sortBy(fn ($a) => $a->session?->starts_at)->values();

                if ($sessions->isEmpty()) {
                    fputcsv($handle, [
                        $student->student_no,
                        $student->user?->name,
                        $registration->event->title,
                        $registration->event->starts_at?->toDateTimeString(),
                        $registration->event->venue,
                        $registration->status->label(),
                        $registration->registered_at?->toDateTimeString(),
                        $registration->checked_in_at?->toDateTimeString(),
                        $registration->checked_out_at?->toDateTimeString(),
                        $registration->check_in_method,
                        '',
                        '',
                        '',
                        $registration->event->academicYear?->label(),
                    ]);

                    continue;
                }

                foreach ($sessions as $attendance) {
                    fputcsv($handle, [
                        $student->student_no,
                        $student->user?->name,
                        $registration->event->title,
                        $registration->event->starts_at?->toDateTimeString(),
                        $registration->event->venue,
                        $registration->status->label(),
                        $registration->registered_at?->toDateTimeString(),
                        $registration->checked_in_at?->toDateTimeString(),
                        $registration->checked_out_at?->toDateTimeString(),
                        $registration->check_in_method,
                        $attendance->session?->title,
                        $attendance->checked_in_at?->toDateTimeString(),
                        $attendance->checked_out_at?->toDateTimeString(),
                        $registration->event->academicYear?->label(),
                    ]);
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
