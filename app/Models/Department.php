<?php

namespace App\Models;

use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 */
#[Fillable(['code', 'name'])]
class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    /** College program prefixes — BSIS, BSIT, ACT-*, BTVTED-*, DHRT, DHT, DIT, DMAT … */
    private const COLLEGE_PREFIXES = ['ACT', 'BS', 'BTVTED', 'DHRT', 'DHT', 'DIT', 'DMAT'];

    /** @var array<string, string> */
    public const NAMES = ['COLLEGE' => 'College', 'SHS' => 'Senior High School'];

    /**
     * Department code implied by a program code: SHS-* is senior high, the
     * known college prefixes are college. Anything else (blank, N/A, an
     * unknown abbreviation) stays unset rather than being guessed, so it can
     * be corrected in the import preview.
     */
    public static function codeForProgram(?string $program): ?string
    {
        $program = strtoupper(trim((string) $program));

        if ($program === '' || $program === 'N/A') {
            return null;
        }

        if (str_starts_with($program, 'SHS')) {
            return 'SHS';
        }

        foreach (self::COLLEGE_PREFIXES as $prefix) {
            if (str_starts_with($program, $prefix)) {
                return 'COLLEGE';
            }
        }

        return null;
    }

    /**
     * @return HasMany<Student, $this>
     */
    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }
}
