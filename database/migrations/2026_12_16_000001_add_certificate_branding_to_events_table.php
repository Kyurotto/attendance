<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->string('certificate_template', 20)->default('classic')->after('poster_path');
            $table->string('certificate_issuer', 120)->nullable()->after('certificate_template');
            $table->string('certificate_logo_path')->nullable()->after('certificate_issuer');
            $table->string('certificate_signature_path')->nullable()->after('certificate_logo_path');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn([
                'certificate_template',
                'certificate_issuer',
                'certificate_logo_path',
                'certificate_signature_path',
            ]);
        });
    }
};
