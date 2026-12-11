<?php

namespace App\Support;

use App\Models\Certificate;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\File;

class CertificateRenderer
{
    public function __construct(
        private readonly CertificateBranding $branding = new CertificateBranding,
    ) {
        //
    }

    /**
     * Render the certificate as a PDF binary string.
     */
    public function render(Certificate $certificate): string
    {
        $dompdf = $this->dompdf();

        $dompdf->loadHtml($this->html($certificate), 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Render the certificate markup for the template chosen on the event.
     */
    public function html(Certificate $certificate): string
    {
        $event = $certificate->registration->event;

        return view($event->certificateTemplate()->view(), $this->viewData($certificate))->render();
    }

    /**
     * The data shared by every certificate template.
     *
     * @return array{
     *     certificate: Certificate,
     *     registration: Registration,
     *     event: Event,
     *     attendee: User,
     *     logo: string|null,
     *     signature: string|null,
     *     issuer: string
     * }
     */
    public function viewData(Certificate $certificate): array
    {
        $registration = $certificate->registration;
        $event = $registration->event;

        return [
            'certificate' => $certificate,
            'registration' => $registration,
            'event' => $event,
            'attendee' => $registration->user,
            'logo' => $this->branding->dataUri($event->certificate_logo_path),
            'signature' => $this->branding->dataUri($event->certificate_signature_path),
            'issuer' => $event->certificateIssuer(),
        ];
    }

    private function dompdf(): Dompdf
    {
        $tempDir = storage_path('app/dompdf/tmp');
        $fontDir = storage_path('app/dompdf/fonts');

        File::ensureDirectoryExists($tempDir);
        File::ensureDirectoryExists($fontDir);

        return new Dompdf([
            'chroot' => base_path(),
            'tempDir' => $tempDir,
            'fontDir' => $fontDir,
            'fontCache' => $fontDir,
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
        ]);
    }
}
