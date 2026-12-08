<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editing a record that could only be marked mistaken: the old row is marked
 * mistaken (exactly as before, so every sum keeps leaving it out) and a new
 * row is written in its place. The new row names the row it replaces
 * (`revision_of_id`) and who made the edit (`edited_by`).
 */
return new class extends Migration
{
    private const TABLES = ['stock_movements', 'trip_stops'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->foreignId('revision_of_id')->nullable()->constrained($table)->nullOnDelete();
                $t->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('edited_by');
                $t->dropConstrainedForeignId('revision_of_id');
            });
        }
    }
};
