<?php

namespace App\Http\Controllers;

use App\Support\AnalyticsReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAnalyticsExportController extends Controller
{
    /**
     * Download the cross-event analytics table as CSV.
     */
    public function __invoke(Request $request): StreamedResponse
    {
        abort_unless(Auth::user()->isAdmin(), 403);

        $period = $request->query('period');
        $academicYearId = $request->integer('academic_year') ?: null;
        $report = AnalyticsReport::forPeriod(
            is_string($period) ? $period : AnalyticsReport::DEFAULT_PERIOD,
            $academicYearId,
        );

        $rows = $report->events();

        $filename = 'analytics-'.$report->periodKey().'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'Event',
                'Slug',
                'Organizer',
                'Starts at',
                'Status',
                'Registered',
                'Checked in',
                'Timed out',
                'Waitlisted',
                'Cancelled',
                'Attendance %',
                'Capacity',
                'Capacity filled %',
                'Feedback responses',
                'Average rating',
                'Academic year',
            ]);

            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row['title'],
                    $row['slug'],
                    $row['organizer'],
                    $row['starts_at']->toDateTimeString(),
                    $row['status']->label(),
                    $row['registered'],
                    $row['checked_in'],
                    $row['timed_out'] ?? 0,
                    $row['waitlisted'],
                    $row['cancelled'],
                    $row['attendance_rate'],
                    $row['capacity'],
                    $row['fill_rate'],
                    $row['feedback_count'],
                    $row['feedback_average'],
                    $row['academic_year'],
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
