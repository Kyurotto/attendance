<x-layouts::auth :title="__('Register')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Create an account')" :description="__('Enter your details below to create your account')" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('register.store') }}" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            @csrf
            <!-- Name -->
            <div class="sm:col-span-2">
                <flux:input
                    name="name"
                    :label="__('Name')"
                    :value="old('name')"
                    type="text"
                    required
                    autofocus
                    autocomplete="name"
                    :placeholder="__('Full name')"
                />
            </div>

            <!-- Student number -->
            <flux:input
                name="student_no"
                :label="__('Student number')"
                :value="old('student_no')"
                type="text"
                required
                autocomplete="off"
                placeholder="2026-00001"
            />

            <!-- Division, program and section, so admins know College or SHS at a glance -->
            <flux:select name="division_id" id="division_id" :label="__('Division')" :placeholder="__('Select division')" required>
                @foreach ($divisions as $division)
                    <flux:select.option :value="$division->id">{{ $division->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select name="program_id" id="program_id" :label="__('Program / strand')" :placeholder="__('Select program or strand')" required disabled></flux:select>

            <flux:select name="section_id" id="section_id" :label="__('Section')" :placeholder="__('Select section')" required disabled></flux:select>

            <!-- Email Address -->
            <div class="sm:col-span-2">
                <flux:input
                    name="email"
                    :label="__('Email address')"
                    :value="old('email')"
                    type="email"
                    required
                    autocomplete="email"
                    placeholder="email@example.com"
                />
            </div>

            <!-- Password -->
            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <!-- Confirm Password -->
            <flux:input
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Confirm password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <div class="flex items-center justify-end sm:col-span-2">
                <flux:button type="submit" variant="primary" class="w-full" data-test="register-user-button">
                    {{ __('Create account') }}
                </flux:button>
            </div>
        </form>

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-zinc-600 dark:text-zinc-400">
            <span>{{ __('Already have an account?') }}</span>
            <flux:link :href="route('login')" wire:navigate>{{ __('Log in') }}</flux:link>
        </div>
    </div>

    <script>
        // Filter the program and section lists by the chosen division, without a round trip.
        const academic = @js($divisions->map(fn ($division) => [
            'id' => (string) $division->id,
            'programs' => $division->programs->map(fn ($program) => [
                'id' => (string) $program->id,
                'code' => $program->code,
                'sections' => $program->sections->map(fn ($section) => [
                    'id' => (string) $section->id,
                    'name' => $section->name,
                ])->all(),
            ])->all(),
        ])->all());

        const previous = {
            division: @js((string) old('division_id')),
            program: @js((string) old('program_id')),
            section: @js((string) old('section_id')),
        };

        const divisionSelect = document.getElementById('division_id');
        const programSelect = document.getElementById('program_id');
        const sectionSelect = document.getElementById('section_id');

        const refill = (select, items) => {
            [...select.options].forEach((option) => {
                if (option.value !== '') {
                    option.remove();
                }
            });

            items.forEach(([value, label]) => select.add(new Option(label, value)));
        };

        const findDivision = () => academic.find((item) => item.id === divisionSelect.value) ?? null;

        const findProgram = () => {
            const division = findDivision();

            return division ? division.programs.find((item) => item.id === programSelect.value) ?? null : null;
        };

        const fillPrograms = () => {
            const division = findDivision();

            refill(programSelect, division ? division.programs.map((program) => [program.id, program.code]) : []);
            programSelect.disabled = division === null;
        };

        const fillSections = () => {
            const program = findProgram();

            refill(sectionSelect, program ? program.sections.map((section) => [section.id, section.name]) : []);
            sectionSelect.disabled = program === null;
        };

        divisionSelect.addEventListener('change', () => {
            fillPrograms();
            fillSections();
        });

        programSelect.addEventListener('change', fillSections);

        if (previous.division !== '') {
            divisionSelect.value = previous.division;
        }

        fillPrograms();

        if (previous.program !== '') {
            programSelect.value = previous.program;
        }

        fillSections();

        if (previous.section !== '') {
            sectionSelect.value = previous.section;
        }
    </script>
</x-layouts::auth>
