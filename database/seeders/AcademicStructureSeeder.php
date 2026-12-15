<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\Division;
use App\Models\Program;
use App\Models\Section;
use Illuminate\Database\Seeder;

class AcademicStructureSeeder extends Seeder
{
    /**
     * Program code => [division code, program name].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const PROGRAMS = [
        'BSIS' => ['COLLEGE', 'BS Information Systems'],
        'BTVTED' => ['COLLEGE', 'Bachelor of Technical-Vocational Teacher Education'],
        'DMAT' => ['COLLEGE', 'DMAT'],
        'DHRT' => ['COLLEGE', 'DHRT'],
        'DHT' => ['COLLEGE', 'DHT'],
        'HUMSS' => ['SHS', 'Humanities and Social Sciences'],
        'STEM' => ['SHS', 'Science, Technology, Engineering and Mathematics'],
        'ABM' => ['SHS', 'Accountancy, Business and Management'],
        'TVL-ICT' => ['SHS', 'Technical-Vocational-Livelihood (ICT)'],
        'TVL-HE' => ['SHS', 'Technical-Vocational-Livelihood (Home Economics)'],
        'ACAD' => ['SHS', 'Academic'],
        'GAS' => ['SHS', 'General Academic Strand'],
    ];

    /**
     * Program code => [year or grade level, section name].
     *
     * @var array<string, list<string>>
     */
    private const SECTIONS = [
        'BSIS' => ['1|1A', '1|1B', '2|2', '3|3', '4|4'],
        'BTVTED' => ['1|1', '2|2'],
        'DMAT' => ['1|1'],
        'DHRT' => ['2|2', '3|3'],
        'DHT' => ['1|1A', '1|1B', '1|1C'],
        'HUMSS' => [
            '11|G11 Amiable',
            '11|G11 Benevolent',
            '11|G11 Assertive',
            '11|G11 Boldness-HUMSS',
            '12|G12 Anthurium',
            '12|G12 Bluebell',
            '12|G12 Beaucarnea-HUMSS2',
            '12|G12 Beaucarnea-HUMSS',
            '12|G12 Anthurium - HUMSS',
        ],
        'STEM' => [
            '11|G11 Assertive-STEM2',
            '11|G11 Assertive -STEM',
            '11|G11 Assertive - STEM 2.0',
            '11|G11 Boldness -STEM',
            '12|G12 Azalea',
            '12|G12 Beaucarnea-STEM',
        ],
        'ABM' => [
            '11|G11 Adoration -BE',
            '11|G11 Adoration-BE-2.0',
            '11|G11 Boldness -BE',
            '12|G12 Bidens',
            '12|G12 Bidens-ABM2',
            '12|G12-Asters - ABM 2.0',
            '12|G12 Alocasia - ABM',
        ],
        'TVL-ICT' => [
            '11|G11 Authentic',
            '11|G11 Courageous-ANM/PRG',
            '11|G11 Courageous-CSS',
            '11|G11 Authentic -ICT',
            '11|G11 Authentic - ICT 2.0',
            '11|G11 Courageous -CADT',
            '11|G11 Courageous -ICT',
            '12|G12 Alocasia-CSS',
            '12|G12 Asters-ANM/PRG',
            '12|G12 Alocasia - ANM/CSS',
        ],
        'TVL-HE' => [
            '11|G11 Brave',
            '11|G11 Brave -HT',
            '11|11-Brave-HT-2.0',
            '11|G11 Courageous -HT',
            '12|G12 Alocasia-HE',
        ],
        'ACAD' => [
            '11|G11 Adoration-ABM',
            '11|G11 Amiable -ASSH',
            '11|G11-Amiable - ASSH - 2.0',
            '11|G11 Benevolent -ASSH',
            '11|G11 Benevolent - ASSH 2.0',
            '11|G11 Boldness -ASSH',
            '11|G11 Boldness-ABM',
            '12|G12 Asters-GAS',
            '12|G12 Asters-ABM',
        ],
        'GAS' => [
            '12|G12 Alocasia - GAS',
        ],
    ];

    public function run(): void
    {
        $startYear = (int) now()->format('Y');

        foreach ([
            ['name' => ($startYear - 1).'-'.$startYear, 'semester' => '2nd', 'is_active' => false],
            ['name' => $startYear.'-'.($startYear + 1), 'semester' => '1st', 'is_active' => true],
        ] as $academicYear) {
            AcademicYear::query()->updateOrCreate(
                ['name' => $academicYear['name'], 'semester' => $academicYear['semester']],
                ['is_active' => $academicYear['is_active']],
            );
        }

        foreach (self::PROGRAMS as $code => [$divisionCode, $name]) {
            $division = Division::query()->firstOrCreate(
                ['code' => $divisionCode],
                ['name' => $divisionCode === 'SHS' ? 'Senior High School' : 'College'],
            );

            $program = Program::query()->updateOrCreate(
                ['division_id' => $division->id, 'code' => $code],
                ['name' => $name, 'is_active' => true],
            );

            foreach (self::SECTIONS[$code] as $row) {
                [$year, $sectionName] = explode('|', $row, 2);

                Section::query()->updateOrCreate(
                    [
                        'program_id' => $program->id,
                        'academic_year_id' => null,
                        'year_level' => (int) $year,
                        'name' => $sectionName,
                    ],
                    ['is_active' => true],
                );
            }
        }
    }
}
