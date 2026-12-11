<?php

namespace App\Http\Controllers;

use App\Models\Event;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CertificateAssetController extends Controller
{
    /**
     * Stream a private certificate branding image to the event managers.
     */
    public function __invoke(Event $event, string $asset): StreamedResponse
    {
        abort_unless($event->isManagedBy(Auth::user()), 403);

        $path = match ($asset) {
            'logo' => $event->certificate_logo_path,
            'signature' => $event->certificate_signature_path,
            default => null,
        };

        if ($path === null) {
            abort(404);
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            abort(404);
        }

        $mime = $disk->mimeType($path);

        return response()->stream(function () use ($disk, $path): void {
            $stream = $disk->readStream($path);

            if (! is_resource($stream)) {
                return;
            }

            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => is_string($mime) ? $mime : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=60',
        ]);
    }
}
