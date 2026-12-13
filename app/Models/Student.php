<?php

namespace App\Models;

use Database\Factories\StudentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $division_id
 * @property string $student_no
 * @property int|null $department_id
 * @property int|null $program_id
 * @property int|null $section_id
 * @property int|null $academic_year_id
 * @property string|null $program
 * @property int|null $year_level
 * @property string|null $section
 * @property string|null $qr_token
 */
#[Fillable(['user_id', 'division_id', 'student_no', 'department_id', 'program_id', 'section_id', 'academic_year_id', 'program', 'year_level', 'section', 'qr_token'])]
class Student extends Model
{
    /** @use HasFactory<StudentFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (self $student): void {
            $student->qr_token ??= static::generateQrToken();
        });
    }

    public static function generateQrToken(): string
    {
        do {
            $token = Str::lower(Str::random(40));
        } while (static::query()->where('qr_token', $token)->exists());

        return $token;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year_level' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Division, $this>
     */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function programRelation(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function sectionRelation(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    /**
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }
}
