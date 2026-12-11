<?php

use App\Models\Certificate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Verify certificate')] #[Layout('layouts::auth')] class extends Component {
    #[Locked]
    public ?Certificate $certificate = null;

    public function mount(string $code): void
    {
        $this->certificate = Certificate::query()
            ->with(['registration.event.organizer', 'registration.user'])
            ->where('verification_code', $code)
            ->first();
    }
}; ?>

<div class="space-y-6">
    <div class="text-center">
        <flux:heading level="1">{{ __('Certificate verification') }}</flux:heading>
        <flux:subheading>{{ __('Confirm that a certificate was issued for a campus event.') }}</flux:subheading>
    </div>

    @if ($certificate === null)
        <flux:callout variant="danger" icon="x-circle">
            <flux:callout.heading>{{ __('Certificate not found') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('No certificate matches this verification code. Check the code printed on the certificate and try again.') }}
            </flux:callout.text>
        </flux:callout>
    @else
        <flux:callout variant="success" icon="check-badge">
            <flux:callout.heading>{{ __('Valid certificate') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('This certificate was issued by :organizer.', ['organizer' => $certificate->registration->event->organizer->name]) }}
            </flux:callout.text>
        </flux:callout>

        <dl class="grid gap-4 rounded-xl border border-zinc-200 p-5 text-sm dark:border-zinc-700 sm:grid-cols-2">
            <div>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Attendee') }}</dt>
                <dd class="mt-1 font-medium">{{ $certificate->registration->user->name }}</dd>
            </div>

            <div>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Event') }}</dt>
                <dd class="mt-1 font-medium">{{ $certificate->registration->event->title }}</dd>
            </div>

            <div>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Event date') }}</dt>
                <dd class="mt-1 font-medium">{{ $certificate->registration->event->starts_at->format('F j, Y') }}</dd>
            </div>

            <div>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Issued') }}</dt>
                <dd class="mt-1 font-medium">{{ $certificate->issued_at->format('F j, Y') }}</dd>
            </div>
        </dl>
    @endif

    <div class="text-center">
        <flux:button variant="ghost" :href="route('home')" wire:navigate>
            {{ __('Back to home') }}
        </flux:button>
    </div>
</div>
