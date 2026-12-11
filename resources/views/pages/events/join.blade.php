<?php

use App\Enums\EventStatus;
use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationPending;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Event signup')] #[Layout('layouts::auth')] class extends Component {
    #[Locked]
    public Event $event;

    public string $name = '';

    public string $email = '';

    public string $student_no = '';

    public ?int $department_id = null;

    public string $program = '';

    public ?int $year_level = null;

    public string $password = '';

    public string $password_confirmation = '';

    /**
     * Honeypot field. Real visitors never see or fill this in.
     */
    public string $website = '';

    /**
     * The outcome of a successful signup: registered, waitlisted or pending.
     */
    public ?string $outcome = null;

    public function mount(string $token): void
    {
        $event = Event::query()->where('public_token', $token)->first();

        abort_if($event === null, 404);
        abort_unless($event->registrationMode()->isPublic(), 404);
        abort_unless($event->status === EventStatus::Published, 404);

        $this->event = $event;
    }

    /**
     * The departments a guest can pick from.
     *
     * @return Collection<int, Department>
     */
    #[Computed]
    public function departments(): Collection
    {
        return Department::query()->orderBy('name')->get();
    }

    public function signUp(): void
    {
        // A filled honeypot means a bot. Pretend everything worked and stop.
        if ($this->website !== '') {
            $this->outcome = 'registered';

            return;
        }

        abort_unless($this->event->registrationIsOpen(), 403);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'student_no' => ['required', 'string', 'max:30', Rule::unique('students', 'student_no')],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'program' => ['nullable', 'string', 'max:120'],
            'year_level' => ['nullable', 'integer', 'between:1,6'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ], [
            'email.unique' => __('An account already uses this email. Sign in and register from the event page instead.'),
            'student_no.unique' => __('This student number is already registered. Sign in instead.'),
        ]);

        $registration = DB::transaction(function () use ($validated): Registration {
            $event = Event::query()->lockForUpdate()->findOrFail($this->event->id);

            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
            ]);

            $user->student()->create([
                'student_no' => $validated['student_no'],
                'department_id' => $validated['department_id'] ?? null,
                'program' => $validated['program'] ?? null,
                'year_level' => $validated['year_level'] ?? null,
            ]);

            $status = match (true) {
                $event->registrationMode()->requiresApproval() => RegistrationStatus::Pending,
                $event->hasCapacity() => RegistrationStatus::Registered,
                default => RegistrationStatus::Waitlisted,
            };

            return $event->registrations()->create([
                'user_id' => $user->id,
                'status' => $status,
            ]);
        });

        $registration->user->sendEmailVerificationNotification();

        AuditLog::record(
            'registration.public',
            "{$registration->user->name} signed up for {$this->event->title} through the public link.",
            $registration,
            ['mode' => $this->event->registrationMode()->value],
        );

        if ($registration->isPending()) {
            $recipients = collect([$this->event->organizer])
                ->merge($this->event->officers)
                ->unique('id');

            Notification::send($recipients, new RegistrationPending($registration));
        }

        $this->outcome = match ($registration->status) {
            RegistrationStatus::Pending => 'pending',
            RegistrationStatus::Waitlisted => 'waitlisted',
            default => 'registered',
        };
    }
}; ?>

<div class="space-y-6">
    <div class="text-center">
        <flux:heading level="1">{{ __('Sign up for :event', ['event' => $event->title]) }}</flux:heading>
        <flux:subheading>
            {{ $event->starts_at->format('D, M j, Y g:i A') }} · {{ $event->venue }}
        </flux:subheading>
    </div>

    @if ($outcome !== null)
        <flux:callout variant="success" icon="check-circle">
            <flux:callout.heading>
                @if ($outcome === 'pending')
                    {{ __('Signup received') }}
                @elseif ($outcome === 'waitlisted')
                    {{ __('You are on the waitlist') }}
                @else
                    {{ __('You are registered') }}
                @endif
            </flux:callout.heading>

            <flux:callout.text>
                @if ($outcome === 'pending')
                    {{ __('Your account is ready once you verify your email. An organizer or officer will review your signup before you are confirmed.') }}
                @elseif ($outcome === 'waitlisted')
                    {{ __('The event is full, so you are on the waitlist. You will be moved into a slot if someone withdraws.') }}
                @else
                    {{ __('Check your inbox to verify your email, then sign in and open the event page for your QR ticket.') }}
                @endif
            </flux:callout.text>
        </flux:callout>

        <div class="text-center">
            <flux:button variant="ghost" :href="route('login')" wire:navigate>
                {{ __('Go to sign in') }}
            </flux:button>
        </div>
    @elseif (! $event->registrationIsOpen())
        <flux:callout variant="warning" icon="clock">
            <flux:callout.heading>{{ __('Registration is closed') }}</flux:callout.heading>
            <flux:callout.text>
                {{ __('Signups for this event closed on :date.', [
                    'date' => $event->registrationClosesAt()->format('M j, Y g:i A'),
                ]) }}
            </flux:callout.text>
        </flux:callout>
    @else
        @if ($event->registrationMode()->requiresApproval())
            <flux:callout variant="info" icon="clock">
                <flux:callout.text>
                    {{ __('This event asks an organizer to approve each signup. You will get an email once your slot is confirmed.') }}
                </flux:callout.text>
            </flux:callout>
        @endif

        <form wire:submit="signUp" class="space-y-4">
            <div class="hidden" aria-hidden="true">
                <label for="website">{{ __('Website') }}</label>
                <input id="website" type="text" wire:model="website" tabindex="-1" autocomplete="off" />
            </div>

            <flux:input wire:model="name" :label="__('Full name')" type="text" required autocomplete="name" />

            <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="email" />

            <flux:input wire:model="student_no" :label="__('Student number')" type="text" required maxlength="30" placeholder="2026-00001" />

            <flux:select wire:model="department_id" :label="__('Department')" :placeholder="__('No department')">
                <flux:select.option value="">{{ __('No department') }}</flux:select.option>

                @foreach ($this->departments as $department)
                    <flux:select.option :value="$department->id">
                        {{ $department->code }} - {{ $department->name }}
                    </flux:select.option>
                @endforeach
            </flux:select>

            <flux:input wire:model="program" :label="__('Program')" type="text" placeholder="BSIT" maxlength="120" />

            <flux:input wire:model="year_level" :label="__('Year level')" type="number" min="1" max="6" />

            <flux:input wire:model="password" :label="__('Password')" type="password" required autocomplete="new-password" viewable />

            <flux:input wire:model="password_confirmation" :label="__('Confirm password')" type="password" required autocomplete="new-password" viewable />

            <flux:button type="submit" variant="primary" class="w-full">
                {{ __('Create account and sign up') }}
            </flux:button>
        </form>

        <flux:text size="sm" class="text-center">
            {{ __('Already have an account?') }}
            <flux:link :href="route('login')" wire:navigate>{{ __('Sign in') }}</flux:link>
        </flux:text>
    @endif
</div>
