<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editing a note or replacing a file: the old row is marked mistaken (kept as
 * history, left out of every list and count) and the new row names the one it
 * replaces (`revision_of_id`) and who made the edit (`edited_by`).
 */
return new class extends Migration
{
    private const TABLES = ['notes', 'attachments'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->boolean('mistaken')->default(false);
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
                $t->dropColumn('mistaken');
            });
        }
    }
};
