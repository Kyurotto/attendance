<?php

use App\Http\Controllers\AdminAnalyticsExportController;
use App\Http\Controllers\AdminStudentAttendanceExportController;
use App\Http\Controllers\AttendanceReportController;
use App\Http\Controllers\CalendarExportController;
use App\Http\Controllers\CertificateAssetController;
use App\Http\Controllers\CertificateDownloadController;
use App\Http\Controllers\CertificatePreviewController;
use App\Http\Controllers\MyAttendanceExportController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::livewire('verify/{code}', 'pages::certificates.verify')->name('certificates.verify');

Route::livewire('join/{token}', 'pages::events.join')->middleware('throttle:20,1')->name('events.join');

Route::middleware(['auth', 'active'])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

    Route::livewire('events/browse', 'pages::events.browse')->name('events.browse');
    Route::livewire('events/scan/{event}', 'pages::events.scan')->name('events.scan');
    Route::livewire('events/calendar', 'pages::events.calendar')->name('events.calendar');
    Route::get('events/calendar/feed.ics', [CalendarExportController::class, 'all'])->name('events.calendar.feed');
    Route::get('events/{event}/calendar.ics', [CalendarExportController::class, 'event'])->name('events.calendar.event');
    Route::get('my-registrations/calendar.ics', [CalendarExportController::class, 'registrations'])->name('registrations.calendar');
    Route::livewire('my-registrations', 'pages::registrations.index')->name('registrations.index');
    Route::livewire('my-attendance', 'pages::attendance.index')->name('attendance.index');
    Route::get('my-attendance/export', MyAttendanceExportController::class)->name('attendance.export');

    Route::get('certificates/{registration}/download', CertificateDownloadController::class)->name('certificates.download');

    Route::middleware('role:admin,organizer')->prefix('events')->name('events.')->group(function () {
        Route::livewire('/', 'pages::events.index')->name('index');
        Route::livewire('create', 'pages::events.form')->name('create');
        Route::livewire('{event}/edit', 'pages::events.form')->name('edit');
    });

    Route::livewire('events/{event}', 'pages::events.show')->name('events.show');
    Route::livewire('events/{event}/attendees', 'pages::events.attendees')->name('events.attendees');
    Route::livewire('events/{event}/insights', 'pages::events.insights')->name('events.insights');
    Route::livewire('events/{event}/certificate', 'pages::events.certificate-settings')->name('events.certificate');
    Route::livewire('events/{event}/sessions', 'pages::events.sessions')->name('events.sessions');
    Route::livewire('events/{event}/registration', 'pages::events.registration')->name('events.registration');

    Route::get('events/{event}/certificate/preview', CertificatePreviewController::class)->name('events.certificate.preview');
    Route::get('events/{event}/certificate/assets/{asset}', CertificateAssetController::class)
        ->whereIn('asset', ['logo', 'signature'])
        ->name('events.certificate.asset');

    Route::get('events/{event}/attendance-report', AttendanceReportController::class)->name('events.attendance.report');
    Route::livewire('checkin/{token}', 'pages::checkin.show')->middleware('throttle:30,1')->name('checkin.show');

    Route::livewire('events/{event}/check-in', 'pages::checkin.event')
        ->middleware(['signed', 'throttle:60,1'])
        ->name('checkin.event');

    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::livewire('analytics', 'pages::admin.analytics')->name('analytics.index');
        Route::get('analytics/export', AdminAnalyticsExportController::class)->name('analytics.export');
        Route::livewire('divisions', 'pages::admin.divisions')->name('divisions.index');
        Route::livewire('departments', 'pages::admin.departments')->name('departments.index');
        Route::livewire('academic-years', 'pages::admin.academic-years')->name('academic-years.index');
        Route::livewire('programs', 'pages::admin.programs')->name('programs.index');
        Route::livewire('sections', 'pages::admin.sections')->name('sections.index');
        Route::livewire('students', 'pages::admin.students')->name('students.index');
        Route::livewire('students/qr-print', 'pages::admin.students-qr-print')->name('students.qr-print');
        Route::livewire('students/{student}/attendance', 'pages::admin.student-attendance')->name('students.attendance');
        Route::get('students/{student}/attendance/export', AdminStudentAttendanceExportController::class)->name('students.attendance.export');
        Route::livewire('students/{student}/qr', 'pages::admin.student-qr')->name('students.qr');
        Route::livewire('users', 'pages::admin.users')->name('users.index');
        Route::livewire('users/admin', 'pages::admin.users')->name('users.admin');
        Route::livewire('users/students', 'pages::admin.users')->name('users.students');
        Route::livewire('users/organizers', 'pages::admin.users')->name('users.organizers');
        Route::livewire('users/officers', 'pages::admin.users')->name('users.officers');
        Route::livewire('audit-log', 'pages::admin.audit-log')->name('audit.index');
        Route::livewire('events', 'pages::admin.events')->name('events.index');
    });
});

require __DIR__.'/settings.php';
