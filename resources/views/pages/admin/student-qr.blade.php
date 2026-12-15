<?php

use App\Models\Student;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Student QR')] #[Layout('layouts.app')] class extends Component {
    public Student $student;

    public function mount(Student $student): void
    {
        $this->student = $student->load(['user', 'division', 'department', 'programRelation', 'sectionRelation', 'academicYear']);
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-col gap-4 print:hidden sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
        <div>
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('admin.students.index')" wire:navigate>
                {{ __('Back to students') }}
            </flux:button>
            <flux:heading level="1" class="mt-2">{{ __('Student QR ID') }}</flux:heading>
            <flux:subheading>{{ __('Printable QR card for attendance scanning.') }}</flux:subheading>
        </div>
        <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
            <flux:button class="w-full sm:w-auto" variant="outline" icon="clock" :href="route('admin.students.attendance', $student)" wire:navigate>
                {{ __('Attendance history') }}
            </flux:button>
            <flux:button class="w-full sm:w-auto" variant="primary" icon="printer" x-data x-on:click="window.print()">
                {{ __('Print') }}
            </flux:button>
        </div>
    </div>

    <div class="mx-auto w-full max-w-md">
        <div class="rounded-2xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900 sm:p-6 print:max-w-none print:border-zinc-400 print:shadow-none">
            <div class="text-center">
                <flux:text size="sm" class="font-semibold uppercase tracking-wide text-zinc-500">{{ config('app.name') }}</flux:text>
                <flux:heading size="lg" class="mt-2 break-words">{{ $student->user?->name }}</flux:heading>
                <flux:text class="mt-1">{{ $student->student_no }}</flux:text>
            </div>

            <div class="mx-auto mt-6 w-full max-w-xs rounded-xl bg-white p-3" style="max-width: 260px">
                {!! str_replace('<svg ', '<svg style="display:block;width:100%;height:auto;" ', \App\Support\QrCode::svg((string) ($student->qr_token ?: $student->student_no), 260, 1)) !!}
            </div>

            <div class="mt-6 space-y-2 text-sm">
                <div class="flex justify-between gap-4 border-b border-zinc-100 pb-2 dark:border-zinc-800">
                    <span class="text-zinc-500">{{ __('Division') }}</span>
                    <span class="font-medium text-right">{{ $student->division?->name ?? '—' }}</span>
                </div>
                <div class="flex justify-between gap-4 border-b border-zinc-100 pb-2 dark:border-zinc-800">
                    <span class="text-zinc-500">{{ __('Program / Strand') }}</span>
                    <span class="min-w-0 break-words text-right font-medium">{{ $student->programRelation?->name ?? $student->program ?? '—' }}</span>
                </div>
                <div class="flex justify-between gap-4 border-b border-zinc-100 pb-2 dark:border-zinc-800">
                    <span class="text-zinc-500">{{ __('Section') }}</span>
                    <span class="min-w-0 break-words text-right font-medium">{{ $student->sectionRelation?->name ?? $student->section ?? '—' }}</span>
                </div>
                <div class="flex justify-between gap-4 border-b border-zinc-100 pb-2 dark:border-zinc-800">
                    <span class="text-zinc-500">{{ __('Year / Grade') }}</span>
                    <span class="font-medium text-right">{{ $student->sectionRelation?->year_level_label ?? ($student->year_level ? 'Year '.$student->year_level : '—') }}</span>
                </div>
                <div class="flex justify-between gap-4">
                    <span class="text-zinc-500">{{ __('Academic Year') }}</span>
                    <span class="font-medium text-right">{{ $student->academicYear?->name ?? '—' }}</span>
                </div>
            </div>

            <div class="mt-6 rounded-lg bg-zinc-50 p-3 text-center dark:bg-zinc-800/60 print:bg-white">
                <flux:text size="sm">{{ __('Permanent QR Token') }}</flux:text>
                <div class="mt-1 break-all font-mono text-xs text-zinc-600 dark:text-zinc-300">{{ $student->qr_token ?? '—' }}</div>
            </div>
        </div>

        <flux:text size="sm" class="mt-4 text-center print:hidden">
            {{ __('Tip: use your browser print dialog to save as PDF or print the card.') }}
        </flux:text>
    </div>
</div>
