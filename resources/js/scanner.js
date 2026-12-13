let registered = false;
let html5QrcodeModule = null;

const scannerOptions = { fps: 10, qrbox: { width: 240, height: 240 } };
const VIDEO_CONSTRAINTS = { width: { ideal: 640 }, height: { ideal: 480 } };

// Virtual cameras (OBS, Snap, DroidCam, ...) start but only show a placeholder.
const VIRTUAL_CAMERA = /obs|virtual|snap camera|snapcamera|manycam|droidcam|epoccam|iriun|splitcam/i;

// On phones the rear camera is the one pointing at the ticket.
const REAR_CAMERA = /back|rear|environment/i;

function loadHtml5Qrcode() {
    html5QrcodeModule ??= import('html5-qrcode').catch((error) => {
        html5QrcodeModule = null;
        throw error;
    });

    return html5QrcodeModule;
}

function buildVideoConstraints(camera) {
    if (typeof camera === 'string') {
        return { deviceId: { exact: camera }, ...VIDEO_CONSTRAINTS };
    }

    return { ...camera, ...VIDEO_CONSTRAINTS };
}

function waitForVideoReady(container, timeoutMs = 2500) {
    const video = container?.querySelector('video');

    if (! video || video.readyState >= 2) {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        let timer = null;

        const finish = () => {
            video.removeEventListener('playing', finish);
            video.removeEventListener('loadeddata', finish);
            if (timer !== null) {
                window.clearTimeout(timer);
            }
            resolve();
        };

        video.addEventListener('playing', finish, { once: true });
        video.addEventListener('loadeddata', finish, { once: true });
        timer = window.setTimeout(finish, timeoutMs);
    });
}

async function disposeScanner(instance) {
    if (! instance) {
        return;
    }

    try {
        await instance.stop();
    } catch (error) {
        // The scanner was already stopped.
    }

    try {
        instance.clear();
    } catch (error) {
        // Nothing to clear.
    }
}

async function cameraSelection() {
    let cameras = [];

    try {
        // enumerateDevices does not open the camera; getCameras opened it once more
        // and on Windows that second open is what made the preview slow to appear.
        cameras = (await navigator.mediaDevices.enumerateDevices())
            .filter((device) => device.kind === 'videoinput')
            .map((device) => ({ id: device.deviceId, label: device.label }));
    } catch (error) {
        // Enumeration failed; fall back to facingMode attempts.
    }

    // Labels stay empty until camera permission is granted, so filter once we have them.
    if (cameras.length === 0 || cameras.every((camera) => ! camera.label)) {
        // No usable labels yet (permission not granted) — try facingMode instead.
        return {
            attempts: [{ facingMode: 'environment' }, { facingMode: 'user' }],
            onlyVirtual: false,
        };
    }

    const physical = cameras.filter((camera) => ! VIRTUAL_CAMERA.test(camera.label ?? ''));

    if (physical.length > 0) {
        const rear = physical.filter((camera) => REAR_CAMERA.test(camera.label ?? ''));
        const ordered = [...rear, ...physical.filter((camera) => ! rear.includes(camera))];
        return { attempts: ordered.map((camera) => camera.id), onlyVirtual: false };
    }

    // No physical cameras found. Do NOT fall back to virtual cameras on desktop.
    // Mobile path above already handles facingMode; desktop should require a real camera.
    return { attempts: [], onlyVirtual: true };
}

function describeCameraError(error) {
    const message = error?.message ?? String(error ?? '');

    if (/NotReadableError|Could not start video source/i.test(message)) {
        return 'The camera could not be started. Close apps using the camera (Zoom, Teams, OBS Studio, OBS Virtual Camera, Camera app), allow camera access in Windows privacy settings, then try again. You can still check in attendees from the list.';
    }

    if (/NotAllowedError|Permission|denied/i.test(message)) {
        return 'Camera permission was denied. Allow camera access for this site in the browser, then try again. You can still check in attendees from the list.';
    }

    if (/NotFoundError|Requested device not found|no camera/i.test(message)) {
        return 'No physical camera was detected. Plug in a webcam or enable your laptop camera, then try again. Virtual cameras (OBS, DroidCam, etc.) are not supported. You can still check in attendees from the list.';
    }

    return message;
}

function registerEventScanner() {
    if (registered || ! window.Alpine) {
        return;
    }

    registered = true;

    const eventScanner = ({ onScan, elementId = 'qr-reader' }) => ({
        onScan,
        elementId,
        scanner: null,
        running: false,
        starting: false,
        busy: false,
        error: null,
        startToken: 0,

        preload() {
            if (window.isSecureContext && navigator.mediaDevices?.getUserMedia) {
                loadHtml5Qrcode().catch(() => {});
            }
        },

        async start() {
            if (this.running || this.starting) {
                return;
            }

            this.error = null;

            if (! window.isSecureContext || ! navigator.mediaDevices?.getUserMedia) {
                this.error = 'Camera access requires HTTPS (or localhost). Open this page over HTTPS, or use the check-in button in the attendee list.';

                return;
            }

            const token = ++this.startToken;
            this.starting = true;

            try {
                const { Html5Qrcode, Html5QrcodeSupportedFormats } = await loadHtml5Qrcode();

                if (this.startToken !== token) {
                    return;
                }

                const { attempts, onlyVirtual } = await cameraSelection();

                if (this.startToken !== token) {
                    return;
                }

                if (attempts.length === 0) {
                    this.error = onlyVirtual
                        ? 'Only virtual cameras (such as OBS Virtual Camera) were detected, but virtual cameras are not supported. Please connect a physical webcam or enable your laptop camera.'
                        : 'No camera was detected. Plug in a webcam or enable your laptop camera, then try again.';

                    return;
                }

                const onDecoded = async (decodedText) => {
                    if (this.busy) {
                        return;
                    }

                    this.busy = true;

                    try {
                        await this.onScan(decodedText);
                    } catch (error) {
                        this.error = error?.message ?? String(error);
                    } finally {
                        window.setTimeout(() => {
                            this.busy = false;
                        }, 1500);
                    }
                };

                const formats = Html5QrcodeSupportedFormats?.QR_CODE
                    ? [Html5QrcodeSupportedFormats.QR_CODE]
                    : undefined;

                let lastError = null;

                for (const camera of attempts) {
                    if (this.startToken !== token) {
                        return;
                    }

                    const instance = new Html5Qrcode(
                        this.elementId,
                        formats ? { formatsToSupport: formats } : undefined,
                    );

                    try {
                        await instance.start(
                            camera,
                            { ...scannerOptions, videoConstraints: buildVideoConstraints(camera) },
                            onDecoded,
                            () => {},
                        );

                        if (this.startToken !== token) {
                            await disposeScanner(instance);

                            return;
                        }

                        await waitForVideoReady(document.getElementById(this.elementId));

                        if (this.startToken !== token) {
                            await disposeScanner(instance);

                            return;
                        }

                        this.scanner = instance;
                        this.running = true;

                        return;
                    } catch (error) {
                        lastError = error;
                        await disposeScanner(instance);
                    }
                }

                if (this.startToken === token) {
                    this.error = describeCameraError(lastError);
                    this.running = false;
                }
            } catch (error) {
                if (this.startToken === token) {
                    this.error = describeCameraError(error);
                    this.running = false;
                }
            } finally {
                if (this.startToken === token) {
                    this.starting = false;
                }
            }
        },

        async stop() {
            ++this.startToken;
            this.starting = false;

            const instance = this.scanner;
            this.scanner = null;
            this.running = false;

            await disposeScanner(instance);
        },
    });

    window.Alpine.data('eventScanner', eventScanner);

    // Students: live in-app camera when the page is served over HTTPS (or
    // localhost). Plain http://LAN-IP blocks getUserMedia, so the scan falls
    // back to a camera photo decoded in the browser instead.
    window.Alpine.data('ticketScanner', ({ elementId = 'ticket-qr-reader' } = {}) => ({
        ...eventScanner({ onScan: null, elementId }),

        cameraAvailable: window.isSecureContext && !! navigator.mediaDevices?.getUserMedia,

        async onScan(text) {
            const url = this.checkInUrl(text);

            if (url !== null) {
                window.location.assign(url);
            }
        },

        async handlePhoto(event) {
            const file = event.target.files?.[0];
            event.target.value = '';

            if (! file || this.busy) {
                return;
            }

            this.busy = true;
            this.error = null;

            try {
                const { Html5Qrcode } = await loadHtml5Qrcode();
                const text = await new Html5Qrcode(elementId).scanFile(file, false);
                const url = this.checkInUrl(text);

                if (url !== null) {
                    window.location.assign(url);
                }
            } catch (error) {
                // A refused address already wrote its own message.
                this.error ??= 'Could not read a QR code from that photo. Get the whole code in the frame and try again.';
            } finally {
                this.busy = false;
            }
        },

        // Only this app's own links are followed; any other QR is refused
        // instead of redirecting the student somewhere else.
        checkInUrl(text) {
            let url = null;

            try {
                url = new URL(text, window.location.origin);
            } catch (error) {
                url = null;
            }

            if (url === null || url.host !== window.location.host) {
                this.error = 'That QR code is not an attendance code for this app.';

                return null;
            }

            return url.href;
        },
    }));
}

// Fires once on a full page load, before Alpine initializes any component.
document.addEventListener('alpine:init', registerEventScanner);

// Covers the case where this module runs after Alpine has already started
// (for example after a Livewire `wire:navigate` page swap).
registerEventScanner();
