<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $program_id
 * @property int|null $academic_year_id
 * @property int $year_level
 * @property string $name
 * @property bool $is_active
 */
#[Fillable(['program_id', 'academic_year_id', 'year_level', 'name', 'is_active'])]
class Section extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year_level' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * @return HasMany<Student, $this>
     */
    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    public function label(): string
    {
        return "{$this->year_level}-{$this->name}";
    }

    /**
     * @return Attribute<string|null, never>
     */
    protected function yearLevelLabel(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->year_level !== null ? 'Year '.$this->year_level : null);
    }
}
