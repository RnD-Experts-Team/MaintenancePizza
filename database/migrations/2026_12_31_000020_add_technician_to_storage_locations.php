<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a technician carries is stock too: it sits at a location of his own,
 * made the first time he takes a part (docs/MAINTENANCE.md §5 "With a
 * technician"). Every other location is a place and has no technician.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_locations', function (Blueprint $table) {
            $table->foreignId('technician_id')->nullable()->unique()->after('address')->constrained('technicians')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('storage_locations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('technician_id');
        });
    }
};
