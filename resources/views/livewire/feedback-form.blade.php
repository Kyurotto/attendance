<?php

use App\Models\EventFeedback;
use App\Models\Registration;
use Flux\Flux;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public Registration $registration;

    public int $rating = 0;

    public string $comment = '';

    public bool $submitted = false;

    public function mount(Registration $registration): void
    {
        $this->authorizeAttendee($registration);

        $this->registration = $registration;
        $this->submitted = $registration->feedback !== null;
    }

    public function submit(): void
    {
        $this->authorizeAttendee($this->registration);

        if ($this->registration->feedback()->exists()) {
            $this->submitted = true;

            return;
        }

        $validated = $this->validate([
            'rating' => ['required', 'integer', 'between:'.EventFeedback::MIN_RATING.','.EventFeedback::MAX_RATING],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $comment = trim((string) ($validated['comment'] ?? ''));

        try {
            $this->registration->feedback()->create([
                'rating' => (int) $validated['rating'],
                'comment' => $comment === '' ? null : $comment,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request already stored this attendee's rating.
        }

        $this->reset('rating', 'comment');
        $this->submitted = true;

        Flux::toast(variant: 'success', text: __('Thanks for your feedback!'));
    }

    /**
     * Feedback is reserved for the checked-in attendee once the event has ended.
     */
    private function authorizeAttendee(Registration $registration): void
    {
        abort_unless($registration->user_id === Auth::id(), 403);
        abort_unless($registration->isEligibleForFeedback(), 403);
    }
}; ?>

<div class="space-y-3">
    @if ($submitted)
        <flux:callout variant="success" icon="check-circle">
            <flux:callout.text>
                <span class="block font-medium">{{ __('Thanks for your feedback!') }}</span>

                @if ($this->registration->feedback !== null)
                    <span class="mt-1 block">
                        {{ __('You rated this event :rating out of 5.', ['rating' => $this->registration->feedback->rating]) }}
                    </span>
                @endif
            </flux:callout.text>
        </flux:callout>
    @else
        <form wire:submit="submit" class="space-y-3">
            <div class="space-y-1">
                <flux:text size="sm" class="font-medium">{{ __('How was this event?') }}</flux:text>

                <div class="flex flex-wrap items-center gap-1" role="group" aria-label="{{ __('Event rating') }}">
                    @foreach (range(1, 5) as $star)
                        <button
                            type="button"
                            wire:key="rating-{{ $star }}"
                            wire:click="$set('rating', {{ $star }})"
                            class="rounded-md p-1 text-amber-500 transition hover:bg-amber-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 dark:hover:bg-amber-500/10"
                            aria-label="{{ __('Rate :stars out of 5', ['stars' => $star]) }}"
                            aria-pressed="{{ $rating === $star ? 'true' : 'false' }}"
                        >
                            <flux:icon.star :variant="$rating >= $star ? 'solid' : 'outline'" class="size-6" />
                        </button>
                    @endforeach

                    <flux:text size="sm" class="ms-1 text-zinc-500">
                        {{ $rating > 0 ? __(':rating / 5', ['rating' => $rating]) : __('Select a rating') }}
                    </flux:text>
                </div>

                @error('rating')
                    <flux:text size="sm" class="text-red-600 dark:text-red-400">{{ $message }}</flux:text>
                @enderror
            </div>

            <div class="space-y-1">
                <flux:textarea
                    wire:model="comment"
                    :label="__('Comment (optional)')"
                    rows="2"
                    maxlength="1000"
                />

                <flux:text size="sm" class="text-zinc-500">
                    {{ __('Your response is shared anonymously with the organizer.') }}
                </flux:text>
            </div>

            <flux:button type="submit" variant="primary" icon="paper-airplane" class="w-full">
                {{ __('Submit feedback') }}
            </flux:button>
        </form>
    @endif
</div>
