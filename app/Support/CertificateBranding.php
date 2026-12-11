<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Turns the private branding files stored for an event into base64 data URIs.
 *
 * dompdf runs with remote images disabled, so the certificate templates embed
 * the logo and signature directly instead of pointing at a URL. Branding files
 * live on the private local disk, which keeps them out of the public web root.
 */
class CertificateBranding
{
    /**
     * Images larger than this are ignored rather than bloating every PDF.
     */
    private const MAX_BYTES = 4 * 1024 * 1024;

    /**
     * @var array<string, string>
     */
    private const MIME_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    public function disk(): Filesystem
    {
        return Storage::disk('local');
    }

    /**
     * Read a stored image and return it as a data URI, or null when unusable.
     */
    public function dataUri(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $disk = $this->disk();

        if (! $disk->exists($path)) {
            return null;
        }

        $mime = self::MIME_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;

        if ($mime === null) {
            return null;
        }

        $size = $disk->size($path);

        if ($size > self::MAX_BYTES) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($disk->get($path));
    }
}
