<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL-specific: the deferred foreign key has no equivalent elsewhere.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_id_foreign');

        DB::statement(
            'ALTER TABLE users ADD CONSTRAINT users_role_id_foreign '
            .'FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE SET NULL '
            .'DEFERRABLE INITIALLY DEFERRED'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_id_foreign');

        DB::statement(
            'ALTER TABLE users ADD CONSTRAINT users_role_id_foreign '
            .'FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE SET NULL'
        );
    }
};
