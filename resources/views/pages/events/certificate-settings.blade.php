<?php

use App\Enums\CertificateTemplate;
use App\Models\AuditLog;
use App\Models\Event;
use Flux\Flux;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Certificate branding')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public Event $event;

    public string $template = CertificateTemplate::Classic->value;

    public string $issuer = '';

    public $logo = null;

    public $signature = null;

    /**
     * Cache-busting token for the preview and asset URLs.
     */
    public string $previewToken = '';

    public function mount(Event $event): void
    {
        abort_unless($event->isVisibleTo(Auth::user()), 404);
        abort_unless($event->isManagedBy(Auth::user()), 403);

        $this->event = $event;
        $this->template = $event->certificateTemplate()->value;
        $this->issuer = $event->certificate_issuer ?? '';
        $this->previewToken = Str::random(8);
    }

    public function save(): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $validated = $this->validate([
            'template' => ['required', Rule::enum(CertificateTemplate::class)],
            'issuer' => ['nullable', 'string', 'max:120'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        $issuer = $validated['issuer'] ?? null;

        $this->event->certificate_template = CertificateTemplate::from((string) $validated['template']);
        $this->event->certificate_issuer = is_string($issuer) && trim($issuer) !== '' ? trim($issuer) : null;

        if ($this->logo !== null) {
            $this->event->certificate_logo_path = $this->storeImage($this->logo, 'logo', $this->event->certificate_logo_path);
        }

        if ($this->signature !== null) {
            $this->event->certificate_signature_path = $this->storeImage($this->signature, 'signature', $this->event->certificate_signature_path);
        }

        $this->event->save();

        $this->reset('logo', 'signature');
        $this->previewToken = Str::random(8);
        $this->recordAudit(sprintf(
            '%s updated the certificate branding for %s.',
            Auth::user()->name,
            $this->event->title,
        ));

        Flux::toast(variant: 'success', text: __('Certificate branding saved.'));
    }

    public function removeLogo(): void
    {
        $this->removeImage('certificate_logo_path', 'logo');
    }

    public function removeSignature(): void
    {
        $this->removeImage('certificate_signature_path', 'signature');
    }

    /**
     * Store an uploaded image on the private disk, replacing the previous file.
     */
    private function storeImage(UploadedFile $file, string $name, ?string $existing): string
    {
        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };

        $directory = 'certificates/'.$this->event->id;
        $filename = $name.'.'.$extension;

        $disk = Storage::disk('local');
        $stored = $disk->putFileAs($directory, $file, $filename);

        if (! is_string($stored)) {
            throw new \RuntimeException('Unable to store the certificate image.');
        }

        if ($existing !== null && $existing !== $stored) {
            $disk->delete($existing);
        }

        return $stored;
    }

    private function removeImage(string $column, string $name): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $path = $this->event->getAttribute($column);

        if (is_string($path) && $path !== '') {
            Storage::disk('local')->delete($path);
        }

        $this->event->setAttribute($column, null);
        $this->event->save();

        $this->previewToken = Str::random(8);
        $this->recordAudit(sprintf(
            '%s removed the certificate %s from %s.',
            Auth::user()->name,
            $name,
            $this->event->title,
        ));

        Flux::toast(variant: 'success', text: __('Certificate :name removed.', ['name' => $name]));
    }

    private function recordAudit(string $description): void
    {
        AuditLog::record('event.certificate.updated', $description, $this->event);
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Certificate branding') }}</flux:heading>
            <flux:subheading>
                {{ __('Pick a layout and add a logo, signature and issuer line for :event.', ['event' => $event->title]) }}
            </flux:subheading>
        </div>

        <flux:button variant="ghost" icon="arrow-left" :href="route('events.show', $event)" wire:navigate>
            {{ __('Back to event') }}
        </flux:button>
    </div>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_26rem]">
        <form wire:submit="save" class="space-y-6">
            <div class="space-y-3 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <flux:heading level="2">{{ __('Layout') }}</flux:heading>

                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach (CertificateTemplate::cases() as $option)
                        <button
                            type="button"
                            wire:click="$set('template', '{{ $option->value }}')"
                            @class([
                                'rounded-xl border p-4 text-left transition',
                                'border-blue-500 bg-blue-50/60 dark:border-blue-500 dark:bg-blue-950/30' => $template === $option->value,
                                'border-zinc-200 hover:border-zinc-300 dark:border-zinc-700 dark:hover:border-zinc-600' => $template !== $option->value,
                            ])
                        >
                            <span class="flex items-center justify-between gap-2">
                                <span class="text-sm font-medium">{{ $option->label() }}</span>

                                @if ($template === $option->value)
                                    <flux:icon name="check-circle" variant="solid" class="size-5 text-blue-600" />
                                @endif
                            </span>

                            <flux:text size="sm" class="mt-1 text-zinc-500">{{ $option->description() }}</flux:text>
                        </button>
                    @endforeach
                </div>

                @error('template')
                    <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text>
                @enderror
            </div>

            <div class="space-y-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <flux:heading level="2">{{ __('Branding') }}</flux:heading>

                <flux:input
                    wire:model="issuer"
                    :label="__('Issuer line')"
                    :description="__('Printed above the title, for example your college or office.')"
                    maxlength="120"
                />

                <div class="space-y-2">
                    <flux:heading size="sm">{{ __('Logo') }}</flux:heading>

                    <div class="flex flex-wrap items-center gap-3">
                        @if ($event->certificate_logo_path)
                            <span class="flex size-14 shrink-0 items-center justify-center rounded-lg border border-zinc-200 bg-white p-1 dark:border-zinc-700 dark:bg-zinc-900">
                                <img
                                    src="{{ route('events.certificate.asset', ['event' => $event, 'asset' => 'logo', 'v' => $previewToken]) }}"
                                    alt="{{ __('Current logo') }}"
                                    class="max-h-full max-w-full object-contain"
                                >
                            </span>
                        @endif

                        <input
                            type="file"
                            wire:model="logo"
                            accept="image/png,image/jpeg,image/webp"
                            class="block w-full min-w-0 flex-1 text-sm text-zinc-600 file:me-3 file:rounded-md file:border-0 file:bg-zinc-100 file:px-3 file:py-1.5 file:text-sm file:font-medium dark:text-zinc-300 dark:file:bg-zinc-700 dark:file:text-zinc-100"
                        >

                        @if ($event->certificate_logo_path)
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                wire:click="removeLogo"
                                wire:confirm="{{ __('Remove the logo?') }}"
                            >
                                {{ __('Remove') }}
                            </flux:button>
                        @endif
                    </div>

                    @error('logo')
                        <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text>
                    @enderror

                    <span wire:loading wire:target="logo" class="text-sm text-zinc-500">{{ __('Uploading…') }}</span>

                    <flux:text size="sm" class="text-zinc-500">
                        {{ __('PNG, JPG or WebP, up to 2 MB. A wide logo with a transparent background works best.') }}
                    </flux:text>
                </div>

                <div class="space-y-2">
                    <flux:heading size="sm">{{ __('Signature') }}</flux:heading>

                    <div class="flex flex-wrap items-center gap-3">
                        @if ($event->certificate_signature_path)
                            <span class="flex size-14 shrink-0 items-center justify-center rounded-lg border border-zinc-200 bg-white p-1 dark:border-zinc-700 dark:bg-zinc-900">
                                <img
                                    src="{{ route('events.certificate.asset', ['event' => $event, 'asset' => 'signature', 'v' => $previewToken]) }}"
                                    alt="{{ __('Current signature') }}"
                                    class="max-h-full max-w-full object-contain"
                                >
                            </span>
                        @endif

                        <input
                            type="file"
                            wire:model="signature"
                            accept="image/png,image/jpeg,image/webp"
                            class="block w-full min-w-0 flex-1 text-sm text-zinc-600 file:me-3 file:rounded-md file:border-0 file:bg-zinc-100 file:px-3 file:py-1.5 file:text-sm file:font-medium dark:text-zinc-300 dark:file:bg-zinc-700 dark:file:text-zinc-100"
                        >

                        @if ($event->certificate_signature_path)
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                wire:click="removeSignature"
                                wire:confirm="{{ __('Remove the signature image?') }}"
                            >
                                {{ __('Remove') }}
                            </flux:button>
                        @endif
                    </div>

                    @error('signature')
                        <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text>
                    @enderror

                    <span wire:loading wire:target="signature" class="text-sm text-zinc-500">{{ __('Uploading…') }}</span>

                    <flux:text size="sm" class="text-zinc-500">
                        {{ __('PNG, JPG or WebP, up to 2 MB. The organizer name and title are printed underneath.') }}
                    </flux:text>
                </div>
            </div>

            <flux:button
                type="submit"
                variant="primary"
                icon="check"
                wire:loading.attr="disabled"
                wire:target="save,logo,signature"
            >
                {{ __('Save branding') }}
            </flux:button>
        </form>

        <aside class="space-y-3">
            <div class="flex items-center justify-between gap-2">
                <flux:heading level="2">{{ __('Preview') }}</flux:heading>

                <flux:button
                    size="sm"
                    variant="ghost"
                    icon="arrow-top-right-on-square"
                    :href="route('events.certificate.preview', ['event' => $event, 'v' => $previewToken])"
                    target="_blank"
                >
                    {{ __('Open') }}
                </flux:button>
            </div>

            <iframe
                src="{{ route('events.certificate.preview', ['event' => $event, 'v' => $previewToken]) }}"
                title="{{ __('Certificate preview') }}"
                class="h-[360px] w-full rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 sm:h-[440px]"
            ></iframe>

            <flux:text size="sm" class="text-zinc-500">
                {{ __('The preview shows the last saved branding. On phones, open it in a new tab to view the PDF.') }}
            </flux:text>
        </aside>
    </div>
</div>
