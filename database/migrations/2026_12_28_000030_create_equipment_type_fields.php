<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra fields of an equipment type ("Voltage") and what each unit has in them
 * (docs/MAINTENANCE.md §8).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('equipment_type_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_type_id')->constrained('equipment_types')->cascadeOnDelete();
            $table->string('name');
            $table->string('name_key');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('equipment_unit_values', function (Blueprint $table) {
            $table->foreignId('equipment_unit_id')->constrained('equipment_units')->cascadeOnDelete();
            $table->foreignId('equipment_type_field_id')->constrained('equipment_type_fields')->cascadeOnDelete();
            $table->text('value');
            $table->primary(['equipment_unit_id', 'equipment_type_field_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_unit_values');
        Schema::dropIfExists('equipment_type_fields');
    }
};
