<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Certificate of Participation</title>
    <style>
        @page {
            margin: 0;
        }

        body {
            margin: 0;
            font-family: "DejaVu Sans", sans-serif;
            color: #0f172a;
        }

        .band {
            position: absolute;
            top: 0;
            left: 0;
            width: 72mm;
            height: 210mm;
            background: #1d4ed8;
        }

        .band-rule {
            position: absolute;
            top: 140mm;
            left: 16mm;
            width: 40mm;
            border-top: 1px solid #93c5fd;
        }

        .band-logo {
            position: absolute;
            top: 16mm;
            left: 8mm;
            width: 56mm;
            height: 28mm;
            background: #ffffff;
            text-align: center;
        }

        .band-logo img {
            height: 20mm;
            margin-top: 4mm;
        }

        .band-mark {
            position: absolute;
            top: 22mm;
            left: 8mm;
            width: 56mm;
            text-align: center;
            color: #ffffff;
            font-size: 26px;
            font-weight: bold;
            letter-spacing: 2px;
        }

        .band-mark-rule {
            position: absolute;
            top: 36mm;
            left: 26mm;
            width: 20mm;
            border-top: 2px solid #93c5fd;
        }

        .band-issuer {
            position: absolute;
            bottom: 18mm;
            left: 8mm;
            width: 56mm;
            text-align: center;
            color: #dbeafe;
            font-size: 9px;
            letter-spacing: 2px;
            text-transform: uppercase;
            line-height: 1.5;
        }

        .content {
            position: absolute;
            top: 26mm;
            left: 92mm;
            width: 178mm;
        }

        .eyebrow {
            font-size: 10px;
            letter-spacing: 3px;
            text-transform: uppercase;
            color: #1d4ed8;
            font-weight: bold;
        }

        .title {
            margin-top: 3mm;
            font-size: 32px;
            font-weight: bold;
            color: #0f172a;
        }

        .awarded {
            margin-top: 9mm;
            font-size: 10px;
            letter-spacing: 2px;
            text-transform: uppercase;
            color: #64748b;
        }

        .name {
            margin-top: 4mm;
            font-size: 28px;
            font-weight: bold;
            color: #1d4ed8;
        }

        .rule {
            margin-top: 3mm;
            width: 110mm;
            border-top: 1px solid #cbd5e1;
        }

        .event-label {
            margin-top: 8mm;
            font-size: 11px;
            color: #64748b;
        }

        .event {
            margin-top: 1mm;
            font-size: 19px;
            font-weight: bold;
            color: #0f172a;
        }

        .meta {
            margin-top: 2mm;
            font-size: 11px;
            color: #475569;
            line-height: 1.6;
        }

        .signature {
            position: absolute;
            bottom: 26mm;
            left: 92mm;
            width: 130mm;
        }

        .signature img {
            height: 12mm;
            margin-bottom: 1mm;
        }

        .signature-line {
            width: 64mm;
            border-top: 1px solid #94a3b8;
        }

        .signature-name {
            margin-top: 2mm;
            font-size: 12px;
            font-weight: bold;
            color: #0f172a;
        }

        .signature-role {
            margin-top: 1mm;
            font-size: 9px;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: #64748b;
        }

        .verify {
            position: absolute;
            bottom: 10mm;
            left: 92mm;
            width: 178mm;
            font-size: 8px;
            color: #94a3b8;
            line-height: 1.5;
        }
    </style>
</head>
<body class="template-modern">
    <div class="band">
        @if ($logo)
            <div class="band-logo"><img src="{{ $logo }}" alt=""></div>
        @else
            <div class="band-mark">Certificate</div>
            <div class="band-mark-rule"></div>
        @endif

        <div class="band-rule"></div>

        <div class="band-issuer">{{ $issuer }}</div>
    </div>

    <div class="content">
        <div class="eyebrow">Certificate of Participation</div>
        <div class="title">{{ $event->title }}</div>

        <div class="awarded">This certificate is awarded to</div>
        <div class="name">{{ $attendee->name }}</div>
        <div class="rule"></div>

        <div class="event-label">for attending</div>
        <div class="meta">
            {{ $event->starts_at->format('F j, Y') }}
            @if ($event->ends_at)
                &middot; {{ $event->starts_at->format('g:i A') }} to {{ $event->ends_at->format('g:i A') }}
            @endif
            <br>{{ $event->venue }}
        </div>
    </div>

    <div class="signature">
        @if ($signature)
            <img src="{{ $signature }}" alt="">
        @endif

        <div class="signature-line"></div>
        <div class="signature-name">{{ $event->organizer->name }}</div>
        <div class="signature-role">Event Organizer</div>
    </div>

    <div class="verify">
        Verification code: {{ $certificate->verification_code }} &middot; {{ $certificate->verificationUrl() }}
    </div>
</body>
</html>
