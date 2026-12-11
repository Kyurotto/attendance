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
            color: #1e293b;
        }

        .frame {
            position: absolute;
            top: 8mm;
            left: 8mm;
            width: 281mm;
            height: 194mm;
            border: 2px solid #1d4ed8;
        }

        .inner {
            position: absolute;
            top: 4mm;
            left: 4mm;
            width: 273mm;
            height: 186mm;
            border: 1px solid #bfdbfe;
        }

        .content {
            position: absolute;
            top: 20mm;
            left: 20mm;
            width: 233mm;
            text-align: center;
        }

        .logo {
            margin-bottom: 5mm;
            text-align: center;
        }

        .logo img {
            height: 17mm;
        }

        .eyebrow {
            font-size: 11px;
            letter-spacing: 4px;
            text-transform: uppercase;
            color: #1d4ed8;
            font-weight: bold;
        }

        .title {
            margin-top: 5mm;
            font-size: 38px;
            font-weight: bold;
            color: #0f172a;
        }

        .awarded {
            margin-top: 8mm;
            font-size: 11px;
            letter-spacing: 3px;
            text-transform: uppercase;
            color: #64748b;
        }

        .name {
            margin-top: 5mm;
            font-size: 30px;
            font-weight: bold;
            color: #1e3a8a;
        }

        .rule {
            width: 120mm;
            margin: 3mm auto 0;
            border-top: 1px solid #cbd5e1;
        }

        .event-label {
            margin-top: 10mm;
            font-size: 13px;
            color: #475569;
        }

        .event {
            margin-top: 2mm;
            font-size: 21px;
            font-weight: bold;
            color: #0f172a;
        }

        .meta {
            margin-top: 2mm;
            font-size: 12px;
            color: #475569;
        }

        .signature {
            position: absolute;
            bottom: 26mm;
            left: 0;
            width: 273mm;
            text-align: center;
        }

        .signature img {
            height: 13mm;
            margin-bottom: 1mm;
        }

        .signature-line {
            width: 70mm;
            margin: 0 auto;
            border-top: 1px solid #94a3b8;
        }

        .signature-name {
            margin-top: 2mm;
            font-size: 13px;
            font-weight: bold;
            color: #0f172a;
        }

        .signature-role {
            margin-top: 1mm;
            font-size: 10px;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: #64748b;
        }

        .verify {
            position: absolute;
            bottom: 10mm;
            left: 0;
            width: 273mm;
            text-align: center;
            font-size: 9px;
            color: #94a3b8;
            line-height: 1.5;
        }
    </style>
</head>
<body class="template-classic">
    <div class="frame">
        <div class="inner">
            <div class="content">
                @if ($logo)
                    <div class="logo"><img src="{{ $logo }}" alt=""></div>
                @endif

                <div class="eyebrow">{{ $issuer }}</div>
                <div class="title">Certificate of Participation</div>
                <div class="awarded">This certificate is awarded to</div>

                <div class="name">{{ $attendee->name }}</div>
                <div class="rule"></div>

                <div class="event-label">for participating in</div>
                <div class="event">{{ $event->title }}</div>
                <div class="meta">
                    held on {{ $event->starts_at->format('F j, Y') }}
                    @if ($event->ends_at)
                        from {{ $event->starts_at->format('g:i A') }} to {{ $event->ends_at->format('g:i A') }}
                    @endif
                    at {{ $event->venue }}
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
                Verification code: {{ $certificate->verification_code }}<br>
                {{ $certificate->verificationUrl() }}
            </div>
        </div>
    </div>
</body>
</html>
