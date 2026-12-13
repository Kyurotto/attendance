<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Support\AttendanceReportPdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceReportController extends Controller
{
    /**
     * Download the attendance report for an event as CSV (default) or PDF.
     */
    public function __invoke(Request $request, Event $event, AttendanceReportPdf $pdf): StreamedResponse
    {
        abort_unless($event->canManageAttendance(Auth::user()), 403);

        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $attendance = (string) $request->query('attendance', '');

        $registrations = $event->registrations()
            ->with(['user.student.department', 'checkedInBy', 'checkedOutBy'])
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';

                $query->where(function ($query) use ($term): void {
                    $query->whereHas('user', function ($query) use ($term): void {
                        $query->where('name', 'like', $term)
                            ->orWhere('email', 'like', $term)
                            ->orWhereHas('student', fn ($student) => $student->where('student_no', 'like', $term));
                    });
                });
            })
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($attendance === 'timed_in', fn ($query) => $query->whereNotNull('checked_in_at')->whereNull('checked_out_at'))
            ->when($attendance === 'timed_out', fn ($query) => $query->whereNotNull('checked_out_at'))
            ->when($attendance === 'not_timed_in', fn ($query) => $query->whereNull('checked_in_at'))
            ->orderBy('id')
            ->get();

        if ($request->query('format') === 'pdf') {
            $binary = $pdf->render($event, $registrations);

            return response()->streamDownload(function () use ($binary): void {
                echo $binary;
            }, 'attendance-'.$event->slug.'-'.now()->format('Y-m-d').'.pdf', [
                'Content-Type' => 'application/pdf',
            ]);
        }

        $filename = 'attendance-'.$event->slug.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($registrations): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'Student number',
                'Name',
                'Email',
                'Department',
                'Program',
                'Status',
                'Registered at',
                'Checked in at',
                'Checked in by',
                'Checked out at',
                'Checked out by',
                'Check-in method',
            ]);

            foreach ($registrations as $registration) {
                $student = $registration->user->student;

                fputcsv($handle, [
                    $student?->student_no,
                    $registration->user->name,
                    $registration->user->email,
                    $student?->department?->code,
                    $student?->program,
                    $registration->status->label(),
                    $registration->registered_at->toDateTimeString(),
                    $registration->checked_in_at?->toDateTimeString(),
                    $registration->checkedInBy?->name,
                    $registration->checked_out_at?->toDateTimeString(),
                    $registration->checkedOutBy?->name,
                    $registration->check_in_method,
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
