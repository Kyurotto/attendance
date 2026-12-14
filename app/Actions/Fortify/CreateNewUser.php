<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\Program;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'student_no' => ['required', 'string', 'max:30', Rule::unique(Student::class, 'student_no')],
            'division_id' => ['required', 'integer', 'exists:divisions,id'],
            'program_id' => ['required', 'integer', Rule::exists('programs', 'id')->where('division_id', $input['division_id'] ?? null)],
            'section_id' => ['required', 'integer', Rule::exists('sections', 'id')->where('program_id', $input['program_id'] ?? null)],
            'password' => $this->passwordRules(),
        ])->validate();

        $program = Program::query()->findOrFail($input['program_id']);
        $section = Section::query()->findOrFail($input['section_id']);

        return DB::transaction(function () use ($input, $program, $section): User {
            $user = User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);

            Student::query()->create([
                'user_id' => $user->id,
                'student_no' => $input['student_no'],
                'division_id' => $program->division_id,
                'department_id' => $program->department_id,
                'program_id' => $program->id,
                'section_id' => $section->id,
                'academic_year_id' => $section->academic_year_id,
                'program' => $program->code,
                'year_level' => $section->year_level,
                'section' => $section->name,
            ]);

            return $user;
        });
    }
}
