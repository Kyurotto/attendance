<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table): void {
            $table->foreignId('division_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->foreignId('program_id')->nullable()->after('department_id')->constrained()->nullOnDelete();
            $table->foreignId('section_id')->nullable()->after('program_id')->constrained()->nullOnDelete();
            $table->foreignId('academic_year_id')->nullable()->after('section_id')->constrained()->nullOnDelete();
            $table->string('qr_token', 64)->nullable()->unique()->after('section');
        });

        DB::table('students')
            ->select('id')
            ->whereNull('qr_token')
            ->orderBy('id')
            ->chunkById(100, function ($students): void {
                foreach ($students as $student) {
                    do {
                        $token = Str::lower(Str::random(40));
                    } while (DB::table('students')->where('qr_token', $token)->exists());

                    DB::table('students')->where('id', $student->id)->update(['qr_token' => $token]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table): void {
            $table->dropUnique(['qr_token']);
            $table->dropConstrainedForeignId('academic_year_id');
            $table->dropConstrainedForeignId('section_id');
            $table->dropConstrainedForeignId('program_id');
            $table->dropConstrainedForeignId('division_id');
            $table->dropColumn('qr_token');
        });
    }
};
