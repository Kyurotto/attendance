<?php

namespace Tests\Feature\Certificates;

use App\Enums\CertificateTemplate;
use App\Models\Certificate;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Support\CertificateRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CertificateBrandingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A valid 1x1 PNG used for upload and rendering assertions.
     */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_guests_are_redirected_from_certificate_settings(): void
    {
        $event = $this->endedEvent();

        $this->get(route('events.certificate', $event))->assertRedirect(route('login'));
    }

    public function test_the_organizer_and_admins_can_open_certificate_settings(): void
    {
        $event = $this->endedEvent();
        $admin = User::factory()->admin()->create();

        $this->actingAs($event->organizer)
            ->get(route('events.certificate', $event))
            ->assertOk()
            ->assertSee(__('Certificate branding'));

        $this->actingAs($admin)
            ->get(route('events.certificate', $event))
            ->assertOk();
    }

    public function test_students_officers_and_other_organizers_cannot_open_certificate_settings(): void
    {
        $event = $this->endedEvent();
        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        foreach ([User::factory()->student()->create(), $officer, User::factory()->organizer()->create()] as $user) {
            Livewire::actingAs($user)
                ->test('pages::events.certificate-settings', ['event' => $event])
                ->assertStatus(403);
        }
    }

    public function test_the_template_and_issuer_are_saved(): void
    {
        $event = $this->endedEvent();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('template', CertificateTemplate::Formal->value)
            ->set('issuer', 'College of Computer Studies')
            ->call('save')
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertSame(CertificateTemplate::Formal, $event->certificate_template);
        $this->assertSame('College of Computer Studies', $event->certificate_issuer);
        $this->assertSame('College of Computer Studies', $event->certificateIssuer());
    }

    public function test_the_issuer_falls_back_when_left_blank(): void
    {
        $event = $this->endedEvent(['certificate_issuer' => 'Temporary Issuer']);

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('issuer', '   ')
            ->call('save')
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertNull($event->certificate_issuer);
        $this->assertSame('Campus Event Attendance', $event->certificateIssuer());
    }

    public function test_an_unknown_template_is_rejected(): void
    {
        $event = $this->endedEvent();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('template', 'neon')
            ->call('save')
            ->assertHasErrors('template');

        $this->assertSame(CertificateTemplate::Classic, $event->refresh()->certificateTemplate());
    }

    public function test_a_logo_is_stored_on_the_private_disk(): void
    {
        $event = $this->endedEvent();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('logo', $this->png())
            ->call('save')
            ->assertHasNoErrors();

        $path = $event->refresh()->certificate_logo_path;

        $this->assertSame('certificates/'.$event->id.'/logo.png', $path);
        Storage::disk('local')->assertExists((string) $path);
    }

    public function test_replacing_a_logo_deletes_the_previous_file(): void
    {
        $event = $this->endedEvent();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('logo', $this->png())
            ->call('save')
            ->assertHasNoErrors();

        Storage::disk('local')->put('certificates/'.$event->id.'/legacy.png', $this->pngBytes());
        $event->refresh()->update(['certificate_logo_path' => 'certificates/'.$event->id.'/legacy.png']);

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('logo', $this->png())
            ->call('save')
            ->assertHasNoErrors();

        Storage::disk('local')->assertMissing('certificates/'.$event->id.'/legacy.png');
        Storage::disk('local')->assertExists('certificates/'.$event->id.'/logo.png');
    }

    public function test_a_logo_can_be_removed(): void
    {
        $event = $this->endedEvent();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('logo', $this->png())
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->call('removeLogo')
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertNull($event->certificate_logo_path);
        Storage::disk('local')->assertMissing('certificates/'.$event->id.'/logo.png');
    }

    public function test_non_image_uploads_are_rejected(): void
    {
        $event = $this->endedEvent();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('signature', $this->fakeUpload('signature.pdf', '%PDF-1.4 not an image'))
            ->call('save')
            ->assertHasErrors('signature');

        $this->assertNull($event->refresh()->certificate_signature_path);
    }

    public function test_the_renderer_uses_the_chosen_template_and_embeds_branding(): void
    {
        $event = $this->endedEvent([
            'certificate_template' => CertificateTemplate::Modern,
            'certificate_issuer' => 'College of Computer Studies',
            'certificate_logo_path' => null,
        ]);

        $registration = $this->checkedInRegistration($event);
        $path = 'certificates/'.$event->id.'/logo.png';
        Storage::disk('local')->put($path, $this->pngBytes());
        $event->update(['certificate_logo_path' => $path]);

        $certificate = Certificate::factory()->create(['registration_id' => $registration->id]);

        $html = (new CertificateRenderer)->html($certificate);

        $this->assertStringContainsString('template-modern', $html);
        $this->assertStringContainsString('College of Computer Studies', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString(e($registration->user->name), $html);
    }

    public function test_the_renderer_falls_back_when_a_branding_file_is_missing(): void
    {
        $event = $this->endedEvent([
            'certificate_logo_path' => 'certificates/missing/logo.png',
        ]);

        $registration = $this->checkedInRegistration($event);
        $certificate = Certificate::factory()->create(['registration_id' => $registration->id]);

        $html = (new CertificateRenderer)->html($certificate);

        $this->assertStringContainsString('template-classic', $html);
        $this->assertStringNotContainsString('data:image', $html);
    }

    public function test_every_template_renders_a_pdf(): void
    {
        foreach (CertificateTemplate::cases() as $template) {
            $event = $this->endedEvent(['certificate_template' => $template]);
            $registration = $this->checkedInRegistration($event);
            $certificate = Certificate::factory()->create(['registration_id' => $registration->id]);

            $pdf = (new CertificateRenderer)->render($certificate);

            $this->assertStringStartsWith('%PDF', $pdf, $template->label().' did not render a PDF.');
        }
    }

    public function test_the_preview_is_manager_only_and_returns_a_pdf(): void
    {
        $event = $this->endedEvent();

        $this->actingAs(User::factory()->student()->create())
            ->get(route('events.certificate.preview', $event))
            ->assertForbidden();

        $this->actingAs($event->organizer)
            ->get(route('events.certificate.preview', $event))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_the_preview_works_before_anyone_has_checked_in(): void
    {
        $event = $this->endedEvent();

        $this->actingAs($event->organizer)
            ->get(route('events.certificate.preview', $event))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_branding_assets_are_streamed_to_managers_only(): void
    {
        $event = $this->endedEvent();
        $path = 'certificates/'.$event->id.'/logo.png';
        Storage::disk('local')->put($path, $this->pngBytes());
        $event->update(['certificate_logo_path' => $path]);

        $this->actingAs(User::factory()->student()->create())
            ->get(route('events.certificate.asset', ['event' => $event, 'asset' => 'logo']))
            ->assertForbidden();

        $this->actingAs($event->organizer)
            ->get(route('events.certificate.asset', ['event' => $event, 'asset' => 'logo']))
            ->assertOk()
            ->assertHeader('content-type', 'image/png');

        $this->actingAs($event->organizer)
            ->get(route('events.certificate.asset', ['event' => $event, 'asset' => 'signature']))
            ->assertNotFound();

        $this->actingAs($event->organizer)
            ->get(route('events.certificate.asset', ['event' => $event, 'asset' => 'poster']))
            ->assertNotFound();
    }

    public function test_saving_branding_is_audited(): void
    {
        $event = $this->endedEvent();

        Livewire::actingAs($event->organizer)
            ->test('pages::events.certificate-settings', ['event' => $event])
            ->set('template', CertificateTemplate::Formal->value)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'event.certificate.updated',
            'auditable_type' => $event->getMorphClass(),
            'auditable_id' => $event->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function endedEvent(array $attributes = []): Event
    {
        return Event::factory()->published()->create(array_merge([
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
            'registration_deadline' => now()->subDays(3),
        ], $attributes));
    }

    private function checkedInRegistration(Event $event, ?User $attendee = null): Registration
    {
        return Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => ($attendee ?? User::factory()->student()->create())->id,
        ]);
    }

    private function png(): UploadedFile
    {
        return $this->fakeUpload('logo.png', $this->pngBytes());
    }

    private function pngBytes(): string
    {
        return (string) base64_decode(self::PNG, true);
    }

    private function fakeUpload(string $name, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }
}
