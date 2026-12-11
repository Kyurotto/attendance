<?php

namespace App\Http\Controllers;

use App\Models\Certificate;
use App\Models\Registration;
use App\Support\CertificateRenderer;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CertificateDownloadController extends Controller
{
    /**
     * Download (or lazily issue) the certificate for a checked-in attendee.
     */
    public function __invoke(Registration $registration, CertificateRenderer $renderer): StreamedResponse
    {
        $user = Auth::user();

        abort_unless(
            $user !== null && ($registration->user_id === $user->id || $registration->event->isManagedBy($user)),
            403,
        );

        abort_unless($registration->hasCompletedRequiredSessions(), 403, __('Only checked-in attendees receive a certificate.'));

        abort_unless($registration->event->hasEnded(), 403, __('Certificates are available after the event ends.'));

        $certificate = $registration->certificate()->firstOrCreate([], [
            'verification_code' => Certificate::generateCode(),
            'issued_at' => now(),
        ]);

        $pdf = $renderer->render($certificate);

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'certificate-'.$registration->event->slug.'.pdf', [
            'Content-Type' => 'application/pdf',
        ]);
    }
}
