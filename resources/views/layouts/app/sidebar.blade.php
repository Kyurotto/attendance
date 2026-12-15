<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:header container class="hidden border-b border-zinc-200 bg-zinc-50 lg:flex dark:border-zinc-700 dark:bg-zinc-900">
            <flux:spacer />

            <livewire:notifications-dropdown />
        </flux:header>

        {{-- collapsible=true: mobile drawer + desktop icon-collapse (collapsible="mobile" hid the desktop collapse button) --}}
        <flux:sidebar sticky :collapsible="true" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse />
            </flux:sidebar.header>

            <flux:sidebar.nav class="gap-1">
                {{-- Section pill (Image 1 pattern, current zinc theme) - hidden in the desktop icon rail --}}
                <div class="mb-1 rounded-lg bg-zinc-200/60 px-2.5 py-1.5 text-[11px] font-bold tracking-wider text-zinc-500 uppercase in-data-flux-sidebar-collapsed-desktop:hidden dark:bg-white/10 dark:text-zinc-300">
                    {{ __('Platform') }}
                </div>

                <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                    {{ __('Dashboard') }}
                </flux:sidebar.item>

                {{-- Collapsible group with chevron (Image 1 pattern) - becomes a hover dropdown in the desktop icon rail --}}
                <flux:sidebar.group
                    :heading="__('Events')"
                    expandable
                    icon="calendar-days"
                    :expanded="request()->routeIs(['events.browse', 'events.show', 'events.calendar', 'registrations.*', 'attendance.*', 'events.index', 'events.create', 'events.edit', 'events.attendees', 'admin.events.*'])"
                >
                    <flux:sidebar.item icon="calendar-days" :href="route('events.browse')" :current="request()->routeIs('events.browse') || request()->routeIs('events.show')" wire:navigate>
                        {{ __('Browse events') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="calendar" :href="route('events.calendar')" :current="request()->routeIs('events.calendar')" wire:navigate>
                        {{ __('Calendar') }}
                    </flux:sidebar.item>

                    @if (! auth()->user()->canManageEvents())
                        <flux:sidebar.item icon="qr-code" :href="route('registrations.index')" :current="request()->routeIs('registrations.*')" wire:navigate>
                            {{ __('My registrations') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item icon="clock" :href="route('attendance.index')" :current="request()->routeIs('attendance.*')" wire:navigate>
                            {{ __('My attendance') }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->canManageEvents())
                        <flux:sidebar.item
                            icon="clipboard-document-list"
                            :href="route('events.index')"
                            :current="request()->routeIs('events.index') || request()->routeIs('events.create') || request()->routeIs('events.edit') || request()->routeIs('events.attendees')"
                            wire:navigate
                        >
                            {{ __('My events') }}
                        </flux:sidebar.item>

                        @if (auth()->user()->isAdmin())
                            <flux:sidebar.item icon="check-badge" :href="route('admin.events.index')" :current="request()->routeIs('admin.events.*')" wire:navigate>
                                {{ __('Event approval') }}
                            </flux:sidebar.item>
                        @endif
                    @endif
                </flux:sidebar.group>

                @if (auth()->user()->isAdmin())
                    <div class="mt-4 mb-1 rounded-lg bg-zinc-200/60 px-2.5 py-1.5 text-[11px] font-bold tracking-wider text-zinc-500 uppercase in-data-flux-sidebar-collapsed-desktop:hidden dark:bg-white/10 dark:text-zinc-300">
                        {{ __('Administration') }}
                    </div>

                    <flux:sidebar.item icon="chart-bar" :href="route('admin.analytics.index')" :current="request()->routeIs('admin.analytics.*')" wire:navigate>
                        {{ __('Analytics') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="squares-2x2" :href="route('admin.divisions.index')" :current="request()->routeIs('admin.divisions.*')" wire:navigate>
                        {{ __('Divisions') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="building-office-2" :href="route('admin.departments.index')" :current="request()->routeIs('admin.departments.*')" wire:navigate>
                        {{ __('Departments') }}
                    </flux:sidebar.item>

                    <flux:sidebar.group :heading="__('Academic Setup')" expandable icon="book-open" :expanded="request()->routeIs(['admin.academic-years.*', 'admin.programs.*', 'admin.sections.*'])">
                        <flux:sidebar.item icon="calendar" :href="route('admin.academic-years.index')" :current="request()->routeIs('admin.academic-years.*')" wire:navigate>
                            {{ __('Academic years') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item icon="book-open" :href="route('admin.programs.index')" :current="request()->routeIs('admin.programs.*')" wire:navigate>
                            {{ __('Programs / Strands') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item icon="queue-list" :href="route('admin.sections.index')" :current="request()->routeIs('admin.sections.*')" wire:navigate>
                            {{ __('Sections') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>

                    {{-- Was a plain group nested inside the Administration disclosure: invisible/broken in the icon rail. Expandable now. --}}
                    <flux:sidebar.group :heading="__('Users')" expandable icon="users" :expanded="request()->routeIs('admin.users.*')">
                        <flux:sidebar.item icon="shield-check" :href="route('admin.users.admin')" :current="request()->routeIs('admin.users.admin')" wire:navigate>
                            {{ __('Admin users') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item icon="academic-cap" :href="route('admin.users.students')" :current="request()->routeIs('admin.users.students')" wire:navigate>
                            {{ __('Student users') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item icon="users" :href="route('admin.users.organizers')" :current="request()->routeIs('admin.users.organizers')" wire:navigate>
                            {{ __('Organizer users') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item icon="identification" :href="route('admin.users.officers')" :current="request()->routeIs('admin.users.officers')" wire:navigate>
                            {{ __('Officer users') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>

                    <flux:sidebar.item icon="academic-cap" :href="route('admin.students.index')" :current="request()->routeIs('admin.students.*')" wire:navigate>
                        {{ __('Students') }}
                    </flux:sidebar.item>

                    <flux:sidebar.item icon="shield-check" :href="route('admin.audit.index')" :current="request()->routeIs('admin.audit.*')" wire:navigate>
                        {{ __('Audit log') }}
                    </flux:sidebar.item>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="border-b border-zinc-200 bg-zinc-50 lg:hidden dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <div class="flex items-center gap-2">
                <livewire:notifications-dropdown />

                <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.heading>{{ __('Appearance') }}</flux:menu.heading>

                    <flux:menu.radio.group x-data x-model="$flux.appearance">
                        <flux:menu.radio value="light">
                            <flux:icon name="sun" class="size-4" /> {{ __('Light') }}
                        </flux:menu.radio>
                        <flux:menu.radio value="dark">
                            <flux:icon name="moon" class="size-4" /> {{ __('Dark') }}
                        </flux:menu.radio>
                        <flux:menu.radio value="system">
                            <flux:icon name="computer-desktop" class="size-4" /> {{ __('System') }}
                        </flux:menu.radio>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
            </div>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>

