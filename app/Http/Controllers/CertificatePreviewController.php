<?php

namespace App\Http\Controllers;

use App\Enums\RegistrationStatus;
use App\Models\Certificate;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\CertificateRenderer;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class CertificatePreviewController extends Controller
{
    /**
     * Render a manager-only, inline preview of the event certificate.
     */
    public function __invoke(Event $event, CertificateRenderer $renderer): Response
    {
        abort_unless($event->isManagedBy(Auth::user()), 403);

        return response($renderer->render($this->sampleCertificate($event)), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="certificate-preview.pdf"',
            'Cache-Control' => 'no-store, max-age=0',
        ]);
    }

    /**
     * A real attendee's certificate when one exists, otherwise a throwaway sample.
     */
    private function sampleCertificate(Event $event): Certificate
    {
        $registration = $event->registrations()
            ->checkedIn()
            ->with('user')
            ->latest('checked_in_at')
            ->first();

        if ($registration === null) {
            $registration = new Registration;
            $registration->status = RegistrationStatus::CheckedIn;
            $registration->setRelation('event', $event);
            $registration->setRelation('user', new User(['name' => 'Sample Attendee']));
        }

        $certificate = new Certificate([
            'verification_code' => 'SAMPLE-0000-0000',
            'issued_at' => now(),
        ]);
        $certificate->setRelation('registration', $registration);

        return $certificate;
    }
}
