<?php

use App\Enums\EventRegistrationMode;
use App\Models\AuditLog;
use App\Models\Event;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Registration settings')] class extends Component {
    #[Locked]
    public Event $event;

    public string $mode = EventRegistrationMode::Members->value;

    public function mount(Event $event): void
    {
        abort_unless($event->isVisibleTo(Auth::user()), 404);
        abort_unless($event->isManagedBy(Auth::user()), 403);

        $this->event = $event;
        $this->mode = $event->registrationMode()->value;
    }

    public function save(): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $validated = $this->validate([
            'mode' => ['required', Rule::enum(EventRegistrationMode::class)],
        ]);

        $mode = EventRegistrationMode::from($validated['mode']);

        $this->event->registration_mode = $mode;

        if ($mode->isPublic()) {
            $this->event->ensurePublicToken();
        }

        $this->event->save();

        AuditLog::record(
            'event.registration.settings',
            sprintf('%s set the registration mode for %s to %s.', Auth::user()->name, $this->event->title, $mode->label()),
            $this->event,
            ['mode' => $mode->value],
        );

        Flux::toast(variant: 'success', text: __('Registration settings saved.'));
    }

    public function regenerate(): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        if (! $this->event->hasPublicLink()) {
            Flux::toast(variant: 'danger', text: __('Enable a public link before regenerating it.'));

            return;
        }

        $this->event->regeneratePublicToken();
        $this->event->save();

        AuditLog::record(
            'event.registration.regenerated',
            sprintf('%s regenerated the public signup link for %s.', Auth::user()->name, $this->event->title),
            $this->event,
        );

        Flux::toast(variant: 'success', text: __('A new link was generated. The old link no longer works.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Registration settings') }}</flux:heading>
            <flux:subheading>
                {{ __('Choose who can register for :event and share a public signup link.', ['event' => $event->title]) }}
            </flux:subheading>
        </div>

        <flux:button variant="ghost" icon="arrow-left" :href="route('events.show', $event)" wire:navigate>
            {{ __('Back to event') }}
        </flux:button>
    </div>

    <form wire:submit="save" class="space-y-6">
        <div class="space-y-3 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <flux:heading level="2">{{ __('Who can register') }}</flux:heading>

            <div class="grid gap-3 sm:grid-cols-3">
                @foreach (EventRegistrationMode::cases() as $option)
                    <button
                        type="button"
                        wire:click="$set('mode', '{{ $option->value }}')"
                        @class([
                            'rounded-xl border p-4 text-left transition',
                            'border-blue-500 bg-blue-50/60 dark:border-blue-500 dark:bg-blue-950/30' => $mode === $option->value,
                            'border-zinc-200 hover:border-zinc-300 dark:border-zinc-700 dark:hover:border-zinc-600' => $mode !== $option->value,
                        ])
                    >
                        <span class="flex items-center justify-between gap-2">
                            <span class="text-sm font-medium">{{ $option->label() }}</span>

                            @if ($mode === $option->value)
                                <flux:icon name="check-circle" variant="solid" class="size-5 text-blue-600" />
                            @endif
                        </span>

                        <flux:text size="sm" class="mt-1 text-zinc-500">{{ $option->description() }}</flux:text>
                    </button>
                @endforeach
            </div>

            @error('mode')
                <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text>
            @enderror
        </div>

        <div class="flex justify-end">
            <flux:button type="submit" variant="primary">{{ __('Save settings') }}</flux:button>
        </div>
    </form>

    @if ($event->hasPublicLink())
        <div class="space-y-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
            <div>
                <flux:heading level="2">{{ __('Public signup link') }}</flux:heading>
                <flux:subheading>
                    {{ __('Share this link with people who do not have an account yet. They create one and sign up in a single step.') }}
                </flux:subheading>
            </div>

            @if ($event->registrationMode()->requiresApproval())
                <flux:callout variant="warning" icon="clock">
                    <flux:callout.text>
                        {{ __('New signups stay pending until an organizer, admin or assigned officer approves them.') }}
                    </flux:callout.text>
                </flux:callout>
            @endif

            @if ($url = $event->publicRegistrationUrl())
                <div class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_auto]">
                    <div class="space-y-2">
                        <flux:input :value="$url" readonly />

                        <div class="flex flex-wrap gap-2">
                            <flux:button
                                size="sm"
                                icon="clipboard"
                                x-data
                                x-on:click="navigator.clipboard.writeText(@js($url))"
                            >
                                {{ __('Copy link') }}
                            </flux:button>

                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="arrow-path"
                                wire:click="regenerate"
                                wire:confirm="{{ __('Generate a new link? The current link will stop working immediately.') }}"
                            >
                                {{ __('Regenerate') }}
                            </flux:button>
                        </div>
                    </div>

                    <div class="mx-auto w-full max-w-[180px] rounded-lg border border-zinc-200 bg-white p-2 dark:border-zinc-700">
                        {!! \App\Support\QrCode::svg($url, 180, 1) !!}
                    </div>
                </div>

                <flux:text size="sm" class="text-zinc-500">
                    {{ __('The link closes automatically when registration for this event closes.') }}
                </flux:text>
            @endif
        </div>
    @endif

    @if ($event->hasPendingRegistrations())
        <flux:callout variant="warning" icon="user-group">
            <flux:callout.text>
                {{ __('Some signups are waiting for approval. Review them from the attendee list.') }}
            </flux:callout.text>
        </flux:callout>
    @endif
</div>
