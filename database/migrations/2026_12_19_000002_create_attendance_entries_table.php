<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attendance_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained()->cascadeOnDelete();
            $table->string('period', 20);
            $table->timestamp('timed_in_at');
            $table->foreignId('timed_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('timed_out_at')->nullable();
            $table->foreignId('timed_out_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('method', 20)->default('qr');
            $table->timestamps();

            $table->unique(['registration_id', 'period']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_entries');
    }
};
