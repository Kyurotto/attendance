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
        Schema::table('events', function (Blueprint $table): void {
            $table->string('morning_time_in_opens', 5)->default('07:00')->after('ends_at');
            $table->string('morning_time_in_closes', 5)->default('08:30')->after('morning_time_in_opens');
            $table->string('morning_time_out_opens', 5)->default('11:00')->after('morning_time_in_closes');
            $table->string('morning_time_out_closes', 5)->default('12:00')->after('morning_time_out_opens');
            $table->string('afternoon_time_in_opens', 5)->default('13:00')->after('morning_time_out_closes');
            $table->string('afternoon_time_in_closes', 5)->default('14:00')->after('afternoon_time_in_opens');
            $table->string('afternoon_time_out_opens', 5)->default('16:00')->after('afternoon_time_in_closes');
            $table->string('afternoon_time_out_closes', 5)->default('17:00')->after('afternoon_time_out_opens');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn([
                'morning_time_in_opens',
                'morning_time_in_closes',
                'morning_time_out_opens',
                'morning_time_out_closes',
                'afternoon_time_in_opens',
                'afternoon_time_in_closes',
                'afternoon_time_out_opens',
                'afternoon_time_out_closes',
            ]);
        });
    }
};
