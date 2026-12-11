# Deploying EventSync

EventSync is a Laravel application. A production deployment needs a web server pointed at
`public/`, a database, a queue worker and the scheduler.

## Baseline

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan key:generate                 # only on a fresh install without APP_KEY
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

Set `APP_ENV=production`, `APP_DEBUG=false` and the real `APP_URL` in `.env`.

## HTTPS is required for QR scanning

The attendee scanner uses `getUserMedia` through `html5-qrcode`. Browsers only expose the camera
on a secure origin, so:

- serve the app over HTTPS everywhere (a reverse proxy such as Caddy, nginx + Let's Encrypt, or a
  managed host that terminates TLS), and
- keep `APP_URL` on the `https://` host. Scanning still works on `http://localhost` for development.

If an officer opens the scanner over plain HTTP on a LAN address, the camera button shows an error;
they can still check attendees in from the attendee list.

Trust the proxy so generated URLs and client IPs are correct:

```php
// bootstrap/app.php
$middleware->trustProxies(at: '*');
```

Only do this when the app actually sits behind a trusted reverse proxy.

## Queue worker

Registration confirmations, waitlist promotions, event reminders and event announcements are
queued notifications. Each one writes an entry to the recipient's in-app notification center and
sends the matching email.

```bash
php artisan queue:work --queue=default --tries=3 --timeout=90
```

Run it under systemd, Supervisor or the host's worker feature. Without a worker, queued
notifications stay in the `jobs` table and are never sent.

## Scheduler

Event reminders are sent hourly by `events:send-reminders`. Add the scheduler to cron:

```cron
* * * * * cd /path/to/eventsync && php artisan schedule:run >> /dev/null 2>&1
```

Run the command manually to test it: `php artisan events:send-reminders`.

## Certificate branding

Organizers add a logo, a signature image and an issuer line on an event's **Certificate** page.
The uploads are written to the private `local` disk under
`storage/app/private/certificates/{event_id}/`, so that directory must be writable by the app user.
No `storage:link` is needed: the PDF embeds the images as data URIs and the settings page streams
them through authenticated, manager-only routes, so the files are never publicly reachable.

Certificates are rendered on every download and never stored, which means branding changes apply
to certificates downloaded afterwards, including ones already issued.

## Mail

The default `.env.example` uses `MAIL_MAILER=log`, which only writes messages to
`storage/logs/laravel.log`. Configure a real transport (SMTP, a transactional email provider, or
Laravel Mailgun/Postmark/SES) and verify with:

```bash
php artisan tinker --execute="Mail::raw('test', fn (\$m) => \$m->to('you@example.com')->subject('EventSync test'));"
```

## Backups and operations

- Schedule database dumps; `audit_logs`, `registrations` and `certificates` are not reproducible.
- Attendance CSV/PDF exports are generated on request, so no storage directory is needed for them.
- Certificates are rendered with dompdf and need `storage/app/dompdf` to stay writable.
- Back up `storage/app/private/certificates` alongside the database; the uploaded logos and
  signatures only exist there.
