<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editing an issue's records (questions, inspections, approvals, bookings,
 * reschedules, warranties) and technician purchases: the old row is marked
 * mistaken (every count and sum already leaves it out) and the new row names
 * the one it replaces (`revision_of_id`) and who edited it (`edited_by`).
 */
return new class extends Migration
{
    private const TABLES = [
        'issue_info_requests',
        'issue_inspections',
        'issue_approvals',
        'assignments',
        'assignment_delays',
        'warranties',
        'technician_purchases',
    ];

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
