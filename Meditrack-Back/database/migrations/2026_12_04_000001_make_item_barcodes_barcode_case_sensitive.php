<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A barcode is compared exactly, letter case included (a scanner reads it as printed).
        // MySQL's default collation ignores case, so "ab-1" would find "Ab-1" and the two could
        // not both be linked. A binary collation makes MySQL match SQLite and the mock.
        // SQLite already compares exactly, so nothing to do there.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE item_barcodes MODIFY barcode VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $collation = config('database.connections.mysql.collation', 'utf8mb4_unicode_ci');
        DB::statement("ALTER TABLE item_barcodes MODIFY barcode VARCHAR(64) CHARACTER SET utf8mb4 COLLATE {$collation} NOT NULL");
    }
};
