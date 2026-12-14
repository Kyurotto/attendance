<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Attendance report</title>
    <style>
        @page {
            margin: 14mm;
        }

        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 10px;
            color: #1e293b;
        }

        .header {
            border-bottom: 2px solid #1d4ed8;
            padding-bottom: 8px;
            margin-bottom: 12px;
        }

        .eyebrow {
            font-size: 8px;
            letter-spacing: 3px;
            text-transform: uppercase;
            color: #1d4ed8;
            font-weight: bold;
        }

        h1 {
            margin: 4px 0 2px;
            font-size: 20px;
            color: #0f172a;
        }

        .meta {
            color: #475569;
            font-size: 10px;
        }

        .summary {
            width: 100%;
            margin-bottom: 12px;
            border-collapse: collapse;
        }

        .summary td {
            border: 1px solid #cbd5e1;
            padding: 6px 8px;
            width: 25%;
        }

        .summary .label {
            display: block;
            font-size: 8px;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #64748b;
        }

        .summary .value {
            font-size: 15px;
            font-weight: bold;
            color: #0f172a;
        }

        table.attendees {
            width: 100%;
            border-collapse: collapse;
        }

        table.attendees th {
            background: #eff6ff;
            border: 1px solid #cbd5e1;
            padding: 6px;
            text-align: left;
            font-size: 9px;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #1e3a8a;
        }

        table.attendees td {
            border: 1px solid #e2e8f0;
            padding: 5px 6px;
        }

        table.attendees tr:nth-child(even) td {
            background: #f8fafc;
        }

        .status {
            font-weight: bold;
        }

        .footer {
            margin-top: 10px;
            font-size: 8px;
            color: #94a3b8;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="eyebrow">EventSync · Attendance report</div>
        <h1>{{ $event->title }}</h1>
        <div class="meta">
            {{ $event->starts_at->format('l, F j, Y g:i A') }}
            @if ($event->ends_at)
                – {{ $event->ends_at->format('g:i A') }}
            @endif
            · {{ $event->venue }} · Organized by {{ $event->organizer->name }}
        </div>
    </div>

    @php
        $checkedIn = $registrations->filter(fn ($registration) => $registration->isCheckedIn())->count();
        $timedOut = $registrations->filter(fn ($registration) => $registration->checked_out_at !== null)->count();
        $active = $registrations->filter(fn ($registration) => $registration->isActive())->count();
        $rate = $active > 0 ? (int) round($checkedIn / $active * 100) : 0;
    @endphp

    <table class="summary">
        <tr>
            <td>
                <span class="label">Registered</span>
                <span class="value">{{ $active }}</span>
            </td>
            <td>
                <span class="label">Checked in</span>
                <span class="value">{{ $checkedIn }}</span>
            </td>
            <td>
                <span class="label">Timed out</span>
                <span class="value">{{ $timedOut }}</span>
            </td>
            <td>
                <span class="label">Attendance rate</span>
                <span class="value">{{ $rate }}%</span>
            </td>
            <td>
                <span class="label">Capacity</span>
                <span class="value">{{ $event->max_participants ?? 'Unlimited' }}</span>
            </td>
        </tr>
    </table>

    <table class="attendees">
        <thead>
            <tr>
                <th style="width: 4%">#</th>
                <th style="width: 18%">Attendee</th>
                <th style="width: 10%">Student no.</th>
                <th style="width: 8%">Dept</th>
                <th style="width: 10%">Status</th>
                <th style="width: 13%">Checked in</th>
                <th style="width: 13%">Timed out</th>
                <th style="width: 12%">In by</th>
                <th style="width: 12%">Out by</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($registrations as $index => $registration)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $registration->user->name }}</td>
                    <td>{{ $registration->user->student?->student_no ?? '—' }}</td>
                    <td>{{ $registration->user->student?->department?->code ?? '—' }}</td>
                    <td class="status">{{ $registration->status->label() }}</td>
                    <td>{{ $registration->checked_in_at?->format('M j, Y g:i A') ?? '—' }}</td>
                    <td>{{ $registration->checked_out_at?->format('M j, Y g:i A') ?? '—' }}</td>
                    <td>{{ $registration->checkedInBy?->name ?? '—' }}</td>
                    <td>{{ $registration->checkedOutBy?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="9">No registrations recorded for this event.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        Generated {{ now()->format('F j, Y g:i A') }} by EventSync.
    </div>
</body>
</html>
