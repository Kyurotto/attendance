<?php

namespace Tests\Feature\Auth;

use App\Models\Division;
use App\Models\Program;
use App\Models\Section;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk();
    }

    public function test_new_users_can_register(): void
    {
        [$division, $program, $section] = $this->academic();

        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'student_no' => '2026-00001',
            'division_id' => $division->id,
            'program_id' => $program->id,
            'section_id' => $section->id,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();

        $this->assertDatabaseHas('students', [
            'student_no' => '2026-00001',
            'division_id' => $division->id,
            'program_id' => $program->id,
            'section_id' => $section->id,
            'year_level' => 1,
        ]);
    }

    public function test_registration_rejects_a_section_from_another_program(): void
    {
        [$division, $program] = $this->academic();
        [, , $otherSection] = $this->academic('BTVTED', '1');

        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'student_no' => '2026-00002',
            'division_id' => $division->id,
            'program_id' => $program->id,
            'section_id' => $otherSection->id,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasErrors('section_id');

        $this->assertDatabaseMissing('students', ['student_no' => '2026-00002']);
    }

    /**
     * @return array{0: Division, 1: Program, 2: Section}
     */
    private function academic(string $code = 'BSIS', string $sectionName = '1A'): array
    {
        $division = Division::query()->firstOrCreate(['code' => 'COLLEGE'], ['name' => 'College']);

        $program = Program::query()->firstOrCreate(
            ['division_id' => $division->id, 'code' => $code],
            ['name' => $code],
        );

        $section = Section::query()->firstOrCreate(
            ['program_id' => $program->id, 'academic_year_id' => null, 'year_level' => 1, 'name' => $sectionName],
            ['is_active' => true],
        );

        return [$division, $program, $section];
    }
}
