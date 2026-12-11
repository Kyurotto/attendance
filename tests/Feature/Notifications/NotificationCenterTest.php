<?php

namespace Tests\Feature\Notifications;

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

    public function test_guests_are_redirected_from_the_notification_center(): void
    {
        $this->get(route('notifications.index'))->assertRedirect(route('login'));
    }

    public function test_the_page_lists_only_the_current_users_notifications(): void
    {
        $user = User::factory()->student()->create();
        $other = User::factory()->student()->create();

        $mine = Event::factory()->published()->create(['title' => 'My Notification Event']);
        $theirs = Event::factory()->published()->create(['title' => 'Their Notification Event']);

        $user->notify(new RegistrationConfirmed($this->registration($user, $mine)));
        $other->notify(new RegistrationConfirmed($this->registration($other, $theirs)));

        $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('My Notification Event')
            ->assertDontSee('Their Notification Event');
    }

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
            ->assertSee('Notifications');

        $this->assertSame(1, $user->unreadNotifications()->count());
    }

    public function test_a_notification_can_be_marked_as_read(): void
    {
        $user = User::factory()->student()->create();
        $registration = $this->registration($user);

        $user->notify(new RegistrationConfirmed($registration));

        $notification = $user->notifications()->firstOrFail();

        $this->actingAs($user);

        Livewire::test('pages::notifications.index')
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

        Livewire::test('pages::notifications.index')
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

        Livewire::test('pages::notifications.index')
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

        Livewire::test('pages::notifications.index')
            ->assertSee('Already Read Event')
            ->set('filter', 'unread')
            ->assertDontSee('Already Read Event')
            ->assertSee('Still Unread Event');
    }

    public function test_a_notification_can_be_deleted(): void
    {
        $user = User::factory()->student()->create();
        $registration = $this->registration($user);
        $user->notify(new RegistrationConfirmed($registration));

        $notification = $user->notifications()->firstOrFail();

        $this->actingAs($user);

        Livewire::test('pages::notifications.index')
            ->call('delete', $notification->id)
            ->assertOk();

        $this->assertDatabaseMissing('notifications', ['id' => $notification->id]);
        $this->assertSame(0, $user->notifications()->count());
    }

    public function test_publishing_an_announcement_notifies_the_attendees(): void
    {
        $organizer = User::factory()->organizer()->create();
        $attendee = User::factory()->student()->create();
        $outsider = User::factory()->student()->create();

        $event = Event::factory()->published()->create(['organizer_id' => $organizer->id]);
        $this->registration($attendee, $event);

        $this->actingAs($organizer);

        Livewire::test('pages::events.show', ['event' => $event])
            ->set('announcementTitle', 'Venue change')
            ->set('announcementBody', 'The venue moved to the main auditorium.')
            ->call('publishAnnouncement')
            ->assertHasNoErrors();

        $this->assertSame(1, $attendee->notifications()->count());
        $this->assertSame(0, $outsider->notifications()->count());

        $notification = $attendee->notifications()->firstOrFail();

        $this->assertSame('Venue change', $notification->data['title']);
        $this->assertSame('The venue moved to the main auditorium.', $notification->data['body']);
        $this->assertSame(route('events.show', ['event' => $event]), $notification->data['url']);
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

    private function registration(User $user, ?Event $event = null): Registration
    {
        return Registration::factory()->create([
            'user_id' => $user->id,
            'event_id' => $event?->id ?? Event::factory()->published(),
        ]);
    }
}
