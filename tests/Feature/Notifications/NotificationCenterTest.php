<?php

namespace Tests\Feature\Notifications;

use App\Livewire\NotificationsDropdown;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\EventReminder;
use App\Notifications\RegistrationConfirmed;
use App\Notifications\WaitlistPromoted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_transactional_notifications_are_stored_for_the_in_app_inbox(): void
    {
        $user = User::factory()->student()->create();
        $registration = $this->registration($user);

        $user->notify(new RegistrationConfirmed($registration));
        $user->notify(new WaitlistPromoted($registration));
        $user->notify(new EventReminder($registration));

        $this->assertSame(3, $user->notifications()->count());

        $notification = $user->notifications()->latest('created_at')->first();

        $this->assertNotNull($notification);
        $this->assertArrayHasKey('title', $notification->data);
        $this->assertArrayHasKey('url', $notification->data);
        $this->assertSame(route('events.show', ['event' => $registration->event]), $notification->data['url']);
    }

    public function test_the_sidebar_renders_with_an_unread_badge(): void
    {
        $user = User::factory()->student()->create();
        $user->notify(new RegistrationConfirmed($this->registration($user)));

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Notifications')
            ->assertSee('1');

        $this->assertSame(1, $user->unreadNotifications()->count());
    }

    public function test_a_notification_can_be_marked_as_read(): void
    {
        $user = User::factory()->student()->create();
        $registration = $this->registration($user);

        $user->notify(new RegistrationConfirmed($registration));

        $notification = $user->notifications()->firstOrFail();

        $this->actingAs($user);

        Livewire::test(NotificationsDropdown::class)
            ->call('markAsRead', $notification->id)
            ->assertOk();

        $this->assertNotNull($notification->fresh()?->read_at);
        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_all_notifications_can_be_marked_as_read(): void
    {
        $user = User::factory()->student()->create();
        $registration = $this->registration($user);

        $user->notify(new RegistrationConfirmed($registration));
        $user->notify(new EventReminder($registration));

        $this->assertSame(2, $user->unreadNotifications()->count());

        $this->actingAs($user);

        Livewire::test(NotificationsDropdown::class)
            ->call('markAllAsRead')
            ->assertOk();

        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_opening_a_notification_marks_it_read_and_redirects_to_its_event(): void
    {
        $user = User::factory()->student()->create();
        $event = Event::factory()->published()->create(['title' => 'Opening Target Event']);
        $registration = $this->registration($user, $event);

        $user->notify(new RegistrationConfirmed($registration));

        $notification = $user->notifications()->firstOrFail();

        $this->actingAs($user);

        Livewire::test(NotificationsDropdown::class)
            ->call('open', $notification->id)
            ->assertRedirect(route('events.show', ['event' => $event]));

        $this->assertNotNull($notification->fresh()?->read_at);
    }

    public function test_the_unread_filter_hides_notifications_that_were_already_read(): void
    {
        $user = User::factory()->student()->create();

        $read = Event::factory()->published()->create(['title' => 'Already Read Event']);
        $unread = Event::factory()->published()->create(['title' => 'Still Unread Event']);

        $user->notify(new RegistrationConfirmed($this->registration($user, $read)));
        $user->notify(new RegistrationConfirmed($this->registration($user, $unread)));

        $user->notifications()
            ->where('data', 'like', '%Already Read Event%')
            ->update(['read_at' => now()]);

        $this->actingAs($user);

        Livewire::test(NotificationsDropdown::class)
            ->assertSee('Already Read Event')
            ->set('unreadOnly', true)
            ->assertDontSee('Already Read Event')
            ->assertSee('Still Unread Event');
    }

    public function test_event_reminders_land_in_the_notification_center(): void
    {
        $user = User::factory()->student()->create();
        $event = Event::factory()->published()->create([
            'starts_at' => now()->addHours(5),
            'ends_at' => now()->addHours(7),
        ]);
        $this->registration($user, $event);

        $this->artisan('events:send-reminders')->assertSuccessful();

        $this->assertSame(1, $user->notifications()->count());
        $this->assertSame(1, $user->unreadNotifications()->count());
    }

    public function test_panel_toggles_and_view_all_loads_beyond_initial_limit(): void
    {
        $user = User::factory()->student()->create();
        $event = Event::factory()->published()->create();
        $registration = $this->registration($user, $event);

        for ($i = 0; $i < 18; $i++) {
            $user->notify(new RegistrationConfirmed($registration));
        }

        $this->actingAs($user);

        Livewire::test(NotificationsDropdown::class)
            ->assertSet('showPanel', false)
            ->call('togglePanel')
            ->assertSet('showPanel', true)
            ->assertCount('notifications', 15)
            ->call('viewAll')
            ->assertSet('showAll', true)
            ->assertCount('notifications', 18)
            ->call('closePanel')
            ->assertSet('showPanel', false);
    }

    public function test_notification_bell_renders_for_all_user_roles(): void
    {
        foreach (['admin', 'officer', 'organizer', 'student'] as $role) {
            $user = User::factory()->{$role}()->create();

            $this->actingAs($user)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertSee('aria-label="Notifications"', false)
                ->assertSee('NOTIFICATIONS');
        }
    }

    private function registration(User $user, ?Event $event = null): Registration
    {
        return Registration::factory()->create([
            'user_id' => $user->id,
            'event_id' => $event?->id ?? Event::factory()->published(),
        ]);
    }
}
