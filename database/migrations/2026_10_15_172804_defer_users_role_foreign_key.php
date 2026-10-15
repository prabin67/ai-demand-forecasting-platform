<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_id_foreign');

        DB::statement(
            'ALTER TABLE users ADD CONSTRAINT users_role_id_foreign '
            .'FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE SET NULL '
            .'DEFERRABLE INITIALLY DEFERRED'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_id_foreign');

        DB::statement(
            'ALTER TABLE users ADD CONSTRAINT users_role_id_foreign '
            .'FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE SET NULL'
        );
    }
};