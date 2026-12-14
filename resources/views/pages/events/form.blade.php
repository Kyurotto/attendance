<?php

use App\Enums\EventRegistrationMode;
use App\Enums\EventStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Notifications\EventUpdated;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Event details')] class extends Component
{
    public ?Event $event = null;

    public ?int $organizer_id = null;

    public string $title = '';

    public string $description = '';

    public string $venue = '';

    public string $starts_at = '';

    public string $ends_at = '';

    public string $registration_deadline = '';

    public string $morning_time_in_opens = '07:00';

    public string $morning_time_in_closes = '08:30';

    public string $morning_time_out_opens = '11:00';

    public string $morning_time_out_closes = '12:00';

    public string $afternoon_time_in_opens = '13:00';

    public string $afternoon_time_in_closes = '14:00';

    public string $afternoon_time_out_opens = '16:00';

    public string $afternoon_time_out_closes = '17:00';

    public ?int $max_participants = null;

    public ?int $academic_year_id = null;

    public string $registration_mode = EventRegistrationMode::Members->value;

    /**
     * @var array<int, int|string>
     */
    public array $officer_ids = [];

    public function mount(?Event $event = null): void
    {
        if ($event === null) {
            $this->organizer_id = Auth::id();
            $this->academic_year_id = AcademicYear::query()->where('is_active', true)->value('id');

            return;
        }

        abort_unless($event->isManagedBy(Auth::user()), 403);
        abort_unless($event->isEditable(Auth::user()), 403);

        $this->event = $event;
        $this->organizer_id = $event->organizer_id;
        $this->title = $event->title;
        $this->description = (string) $event->description;
        $this->venue = $event->venue;
        $this->starts_at = $event->starts_at->format('Y-m-d\TH:i');
        $this->ends_at = $event->ends_at?->format('Y-m-d\TH:i') ?? '';
        $this->registration_deadline = $event->registration_deadline?->format('Y-m-d\TH:i') ?? '';
        $this->max_participants = $event->max_participants;
        $this->academic_year_id = $event->academic_year_id;

        foreach ($this->attendanceWindowFields() as $field) {
            $this->{$field} = (string) ($event->{$field} ?? $this->{$field});
        }
        $this->registration_mode = $event->registrationMode()->value;
        $this->officer_ids = $event->officers()->pluck('users.id')->all();
    }

    public function isEditing(): bool
    {
        return $this->event !== null && $this->event->exists;
    }

    /**
     * The event columns that hold the time in and time out windows.
     *
     * @return array<int, string>
     */
    private function attendanceWindowFields(): array
    {
        return [
            'morning_time_in_opens',
            'morning_time_in_closes',
            'morning_time_out_opens',
            'morning_time_out_closes',
            'afternoon_time_in_opens',
            'afternoon_time_in_closes',
            'afternoon_time_out_opens',
            'afternoon_time_out_closes',
        ];
    }

    /**
     * The academic years an organizer may link the event to.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->orderByDesc('is_active')
            ->orderByDesc('name')
            ->get();
    }

    /**
     * The users that can be assigned as attendance officers.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function officers(): Collection
    {
        return User::query()
            ->whereIn('role', [UserRole::Officer, UserRole::Organizer, UserRole::Admin])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * The users an administrator may assign as the organizer.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function organizers(): Collection
    {
        return User::query()
            ->whereIn('role', [UserRole::Organizer, UserRole::Admin])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'venue' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'registration_deadline' => ['nullable', 'date', 'before_or_equal:starts_at'],
            'morning_time_in_opens' => ['required', 'date_format:H:i'],
            'morning_time_in_closes' => ['required', 'date_format:H:i', 'after:morning_time_in_opens'],
            'morning_time_out_opens' => ['required', 'date_format:H:i'],
            'morning_time_out_closes' => ['required', 'date_format:H:i', 'after:morning_time_out_opens'],
            'afternoon_time_in_opens' => ['required', 'date_format:H:i'],
            'afternoon_time_in_closes' => ['required', 'date_format:H:i', 'after:afternoon_time_in_opens'],
            'afternoon_time_out_opens' => ['required', 'date_format:H:i'],
            'afternoon_time_out_closes' => ['required', 'date_format:H:i', 'after:afternoon_time_out_opens'],
            'max_participants' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'registration_mode' => ['required', Rule::enum(EventRegistrationMode::class)],
            'organizer_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->whereIn('role', [UserRole::Organizer->value, UserRole::Admin->value]),
            ],
            'officer_ids' => ['array'],
            'officer_ids.*' => [
                'integer',
                Rule::exists('users', 'id')->whereIn('role', [
                    UserRole::Officer->value,
                    UserRole::Organizer->value,
                    UserRole::Admin->value,
                ]),
            ],
        ];
    }

    /**
     * Persist the event, optionally submitting it for approval.
     */
    public function save(bool $submit = false): void
    {
        if (! Auth::user()->isAdmin()) {
            $this->organizer_id = Auth::id();
        }

        $validated = $this->validate();

        // Determine the new status:
        // - If submitting for approval: Pending
        // - If already Published and just saving edits: stays Published
        // - Otherwise: Draft
        $isEditingPublished = $this->event !== null && $this->event->status === EventStatus::Published;
        $status = $submit
            ? EventStatus::Pending
            : ($isEditingPublished ? EventStatus::Published : EventStatus::Draft);

        // Check if this is an update to an already-published event that stays published
        $wasPublished = $isEditingPublished;
        $staysPublished = ! $submit && $status === EventStatus::Published;

        DB::transaction(function () use ($validated, $submit, $status, $wasPublished, $staysPublished): void {
            $attributes = [
                'organizer_id' => $validated['organizer_id'],
                'title' => $validated['title'],
                'description' => ($validated['description'] ?? '') !== '' ? $validated['description'] : null,
                'venue' => $validated['venue'],
                'starts_at' => Carbon::parse($validated['starts_at']),
                'ends_at' => ($validated['ends_at'] ?? '') !== '' ? Carbon::parse($validated['ends_at']) : null,
                'registration_deadline' => ($validated['registration_deadline'] ?? '') !== ''
                    ? Carbon::parse($validated['registration_deadline'])
                    : null,
                'max_participants' => $validated['max_participants'] ?? null,
                'academic_year_id' => $validated['academic_year_id'] ?? null,
                'morning_time_in_opens' => $validated['morning_time_in_opens'],
                'morning_time_in_closes' => $validated['morning_time_in_closes'],
                'morning_time_out_opens' => $validated['morning_time_out_opens'],
                'morning_time_out_closes' => $validated['morning_time_out_closes'],
                'afternoon_time_in_opens' => $validated['afternoon_time_in_opens'],
                'afternoon_time_in_closes' => $validated['afternoon_time_in_closes'],
                'afternoon_time_out_opens' => $validated['afternoon_time_out_opens'],
                'afternoon_time_out_closes' => $validated['afternoon_time_out_closes'],
                'status' => $status,
                'submitted_at' => $submit ? Carbon::now() : null,
            ];

            $mode = EventRegistrationMode::from($validated['registration_mode']);

            $attributes['registration_mode'] = $mode;

            if ($mode->isPublic()) {
                $attributes['public_token'] = $this->event?->public_token ?? Event::generatePublicToken();
            }

            if ($submit) {
                $attributes['rejection_reason'] = null;
                $attributes['approved_by'] = null;
                $attributes['approved_at'] = null;
            }

            if ($this->event === null) {
                $attributes['slug'] = $this->uniqueSlug($validated['title']);

                $event = Event::query()->create($attributes);
            } else {
                $event = $this->event;

                if ($event->title !== $validated['title']) {
                    $attributes['slug'] = $this->uniqueSlug($validated['title'], $event->id);
                }

                $event->update($attributes);
            }

            $event->officers()->sync($validated['officer_ids'] ?? []);

            AuditLog::record(
                $submit ? 'event.submitted' : ($this->event === null ? 'event.created' : 'event.updated'),
                $submit
                    ? "Submitted event {$event->title} for approval."
                    : "Saved event {$event->title}.",
                $event,
            );

            // Notify students if a published event was updated and stays published
            if ($wasPublished && $staysPublished && $event->status === EventStatus::Published) {
                $students = User::query()
                    ->where('role', UserRole::Student)
                    ->where('is_active', true)
                    ->get();

                if ($students->isNotEmpty()) {
                    Notification::send($students, new EventUpdated($event));
                }
            }
        });

        Flux::toast(
            variant: 'success',
            text: $submit ? __('Event submitted for approval.') : __('Event saved as draft.'),
        );

        $this->redirectRoute('events.index', navigate: true);
    }

    /**
     * Build a slug that is unique across all events.
     */
    protected function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'event';
        $slug = $base;
        $suffix = 2;

        while (Event::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()
        ) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div>
        <flux:heading level="1">
            {{ $this->isEditing() ? __('Edit event') : __('New event') }}
        </flux:heading>
        <flux:subheading>
            {{ __('Save a draft while you prepare, then submit it for administrator approval.') }}
        </flux:subheading>
    </div>

    @if ($event?->status === EventStatus::Rejected && $event->rejection_reason)
        <flux:callout variant="danger" icon="exclamation-triangle">
            <flux:callout.heading>{{ __('This event was rejected') }}</flux:callout.heading>
            <flux:callout.text>{{ $event->rejection_reason }}</flux:callout.text>
        </flux:callout>
    @endif

    <form wire:submit="save(false)" class="space-y-6">
        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <div class="space-y-4">
                <flux:input wire:model="title" :label="__('Title')" type="text" required maxlength="255" />

                <flux:textarea
                    wire:model="description"
                    :label="__('Description')"
                    rows="5"
                    :description="__('What the event is about, who should attend, and what to bring.')"
                />

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="venue" :label="__('Venue')" type="text" required maxlength="255" />

                    <flux:input
                        wire:model="max_participants"
                        :label="__('Maximum participants')"
                        type="number"
                        min="1"
                        :description="__('Leave blank for unlimited slots.')"
                    />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:select
                        wire:model="academic_year_id"
                        :label="__('Academic year')"
                        :description="__('Attendance for this event is reported under the chosen academic year.')"
                        :placeholder="__('No academic year')"
                    >
                        @foreach ($this->academicYears as $academicYear)
                            <flux:select.option :value="$academicYear->id">
                                {{ $academicYear->label() }}{{ $academicYear->is_active ? ' — '.__('Active') : '' }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if (auth()->user()->isAdmin())
                    <flux:select wire:model="organizer_id" :label="__('Organizer')">
                        @foreach ($this->organizers as $organizer)
                            <flux:select.option :value="$organizer->id">
                                {{ $organizer->name }} — {{ $organizer->role->shortLabel() }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                @endif

                <flux:select
                    wire:model="registration_mode"
                    :label="__('Registration')"
                    :description="__('Public modes create a shareable signup link once the event is published. Manage the link from the event page.')"
                >
                    @foreach (EventRegistrationMode::options() as $value => $label)
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading level="2">{{ __('Schedule') }}</flux:heading>

            <div class="mt-4 grid gap-4 sm:grid-cols-3">
                <flux:input wire:model="starts_at" :label="__('Starts at')" type="datetime-local" required />
                <flux:input wire:model="ends_at" :label="__('Ends at')" type="datetime-local" />
                <flux:input
                    wire:model="registration_deadline"
                    :label="__('Registration deadline')"
                    type="datetime-local"
                    :description="__('Must be on or before the start time.')"
                />
            </div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading level="2">{{ __('Attendance windows') }}</flux:heading>
            <flux:subheading>
                {{ __('Students time in and out by scanning the event QR. A time in after its window is recorded as late while the event runs. Time out only works inside its window. Students have no time out button.') }}
            </flux:subheading>

            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <flux:input wire:model="morning_time_in_opens" :label="__('Morning time in opens')" type="time" required />
                <flux:input wire:model="morning_time_in_closes" :label="__('Morning time in closes')" type="time" required />
                <flux:input wire:model="morning_time_out_opens" :label="__('Morning time out opens')" type="time" required />
                <flux:input wire:model="morning_time_out_closes" :label="__('Morning time out closes')" type="time" required />
                <flux:input wire:model="afternoon_time_in_opens" :label="__('Afternoon time in opens')" type="time" required />
                <flux:input wire:model="afternoon_time_in_closes" :label="__('Afternoon time in closes')" type="time" required />
                <flux:input wire:model="afternoon_time_out_opens" :label="__('Afternoon time out opens')" type="time" required />
                <flux:input wire:model="afternoon_time_out_closes" :label="__('Afternoon time out closes')" type="time" required />
            </div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading level="2">{{ __('Attendance officers') }}</flux:heading>
            <flux:subheading>{{ __('Officers scan QR codes and record attendance on the day of the event.') }}</flux:subheading>

            <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @forelse ($this->officers as $officer)
                    <flux:checkbox
                        wire:model="officer_ids"
                        :value="$officer->id"
                        :label="$officer->name"
                        :description="$officer->role->shortLabel()"
                    />
                @empty
                    <flux:text>{{ __('No active officers are available yet.') }}</flux:text>
                @endforelse
            </div>
        </div>

        <div class="flex flex-wrap justify-end gap-2">
            <flux:button variant="ghost" :href="route('events.index')" wire:navigate>
                {{ __('Cancel') }}
            </flux:button>

            <flux:button type="submit" variant="filled">
                {{ __('Save draft') }}
            </flux:button>

            <flux:button variant="primary" wire:click="save(true)" wire:loading.attr="disabled">
                {{ __('Submit for approval') }}
            </flux:button>
        </div>
    </form>
</div>
