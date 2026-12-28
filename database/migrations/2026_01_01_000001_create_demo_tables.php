<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Tables for the demo page's unsafe mode. They have no constraints, on purpose. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE demo_unsafe_stock (code text PRIMARY KEY, on_hand bigint NOT NULL, reserved bigint NOT NULL);
            CREATE TABLE demo_unsafe_holds (code text NOT NULL, buyer int NOT NULL);
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE demo_unsafe_holds, demo_unsafe_stock');
    }
};
