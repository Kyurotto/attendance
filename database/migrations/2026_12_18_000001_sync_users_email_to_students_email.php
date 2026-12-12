<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sync users.email to students.email when the student has a non-empty email
        // that differs from the user's current email. This fixes existing students
        // whose user record still holds a stale email.
        $sql = <<<'SQL'
            UPDATE users
            INNER JOIN students ON students.user_id = users.id
            SET users.email = students.email
            WHERE students.email <> ''
              AND students.email <> users.email
              AND students.email IS NOT NULL
              AND users.is_active = 1
        SQL;

        DB::statement($sql);
    }

    public function down(): void
    {
        //
    }
};
