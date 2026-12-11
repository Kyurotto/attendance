import { Html5Qrcode } from 'html5-qrcode';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('eventScanner', ({ onScan }) => ({
        scanner: null,
        running: false,
        busy: false,
        error: null,

        async start() {
            if (this.running) {
                return;
            }

            this.error = null;

            try {
                this.scanner = new Html5Qrcode('qr-reader');

                await this.scanner.start(
                    { facingMode: 'environment' },
                    { fps: 10, qrbox: { width: 240, height: 240 } },
                    async (decodedText) => {
                        if (this.busy) {
                            return;
                        }

                        this.busy = true;

                        try {
                            await onScan(decodedText);
                        } finally {
                            window.setTimeout(() => {
                                this.busy = false;
                            }, 1500);
                        }
                    },
                    () => {},
                );

                this.running = true;
            } catch (error) {
                this.error = error?.message ?? String(error);
                this.running = false;
            }
        },

        async stop() {
            if (! this.scanner) {
                return;
            }

            try {
                await this.scanner.stop();
            } catch (error) {
                // The scanner was already stopped.
            }

            try {
                this.scanner.clear();
            } catch (error) {
                // Nothing to clear.
            }

            this.scanner = null;
            this.running = false;
        },
    }));
});
