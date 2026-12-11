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
            font-family: "DejaVu Serif", serif;
            color: #292524;
        }

        .frame {
            position: absolute;
            top: 10mm;
            left: 10mm;
            width: 277mm;
            height: 190mm;
            border: 4px double #78350f;
        }

        .inner {
            position: absolute;
            top: 4mm;
            left: 4mm;
            width: 269mm;
            height: 182mm;
            border: 1px solid #d6d3d1;
        }

        .content {
            position: absolute;
            top: 22mm;
            left: 24mm;
            width: 225mm;
            text-align: center;
        }

        .logo {
            margin-bottom: 5mm;
            text-align: center;
        }

        .logo img {
            height: 16mm;
        }

        .eyebrow {
            font-size: 10px;
            letter-spacing: 5px;
            text-transform: uppercase;
            color: #78350f;
        }

        .title {
            margin-top: 5mm;
            font-size: 34px;
            font-weight: bold;
            color: #1c1917;
        }

        .ornament {
            margin: 4mm auto 0;
            width: 60mm;
            border-top: 1px solid #b45309;
        }

        .awarded {
            margin-top: 7mm;
            font-size: 10px;
            letter-spacing: 3px;
            text-transform: uppercase;
            color: #78716c;
        }

        .name {
            margin-top: 5mm;
            font-size: 29px;
            font-weight: bold;
            color: #1c1917;
        }

        .rule {
            width: 110mm;
            margin: 3mm auto 0;
            border-top: 1px solid #d6d3d1;
        }

        .event-label {
            margin-top: 9mm;
            font-size: 11px;
            color: #57534e;
        }

        .event {
            margin-top: 2mm;
            font-size: 19px;
            font-weight: bold;
            color: #1c1917;
        }

        .meta {
            margin-top: 2mm;
            font-size: 11px;
            color: #57534e;
            line-height: 1.6;
        }

        .signature {
            position: absolute;
            bottom: 26mm;
            left: 0;
            width: 269mm;
            text-align: center;
        }

        .signature img {
            height: 12mm;
            margin-bottom: 1mm;
        }

        .signature-line {
            width: 66mm;
            margin: 0 auto;
            border-top: 1px solid #a8a29e;
        }

        .signature-name {
            margin-top: 2mm;
            font-size: 12px;
            font-weight: bold;
            color: #1c1917;
        }

        .signature-role {
            margin-top: 1mm;
            font-size: 9px;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: #78716c;
        }

        .verify {
            position: absolute;
            bottom: 11mm;
            left: 0;
            width: 269mm;
            text-align: center;
            font-size: 8px;
            color: #a8a29e;
            line-height: 1.5;
        }
    </style>
</head>
<body class="template-formal">
    <div class="frame">
        <div class="inner">
            <div class="content">
                @if ($logo)
                    <div class="logo"><img src="{{ $logo }}" alt=""></div>
                @endif

                <div class="eyebrow">{{ $issuer }}</div>
                <div class="title">Certificate of Participation</div>
                <div class="ornament"></div>
                <div class="awarded">This certificate is presented to</div>

                <div class="name">{{ $attendee->name }}</div>
                <div class="rule"></div>

                <div class="event-label">in recognition of participation in</div>
                <div class="event">{{ $event->title }}</div>
                <div class="meta">
                    {{ $event->venue }}, {{ $event->starts_at->format('F j, Y') }}
                    @if ($event->ends_at)
                        <br>{{ $event->starts_at->format('g:i A') }} &ndash; {{ $event->ends_at->format('g:i A') }}
                    @endif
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
