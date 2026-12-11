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

        if ($request->query('format') === 'pdf') {
            $binary = $pdf->render($event);

            return response()->streamDownload(function () use ($binary): void {
                echo $binary;
            }, 'attendance-'.$event->slug.'-'.now()->format('Y-m-d').'.pdf', [
                'Content-Type' => 'application/pdf',
            ]);
        }

        $registrations = $event->registrations()
            ->with(['user.student.department', 'checkedInBy'])
            ->orderBy('id')
            ->get();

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
                    $registration->check_in_method,
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
