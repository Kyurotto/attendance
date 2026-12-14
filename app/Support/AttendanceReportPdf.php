<?php

namespace App\Support;

use App\Models\Event;
use App\Models\Registration;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\File;

class AttendanceReportPdf
{
    /**
     * Render the event attendance report as a PDF binary string.
     *
     * @param  iterable<int, Registration>|null  $registrations
     */
    public function render(Event $event, ?iterable $registrations = null): string
    {
        $event->loadMissing('organizer');

        $registrations ??= $event->registrations()
            ->with(['user.student.department', 'checkedInBy', 'checkedOutBy'])
            ->orderBy('id')
            ->get();

        $tempDir = storage_path('app/dompdf/tmp');
        $fontDir = storage_path('app/dompdf/fonts');

        File::ensureDirectoryExists($tempDir);
        File::ensureDirectoryExists($fontDir);

        $dompdf = new Dompdf([
            'chroot' => base_path(),
            'tempDir' => $tempDir,
            'fontDir' => $fontDir,
            'fontCache' => $fontDir,
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
        ]);

        $dompdf->loadHtml(
            view('reports.attendance', [
                'event' => $event,
                'registrations' => $registrations,
            ])->render(),
            'UTF-8',
        );

        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return $dompdf->output();
    }
}
