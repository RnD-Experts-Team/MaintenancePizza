<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The store profile (docs/MAINTENANCE.md §8): who supplies each store, what
 * equipment it has and had, and which catalog issues affect which equipment.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('utility_providers', function (Blueprint $table) {
            $table->id();
            $table->string('utility', 20);
            $table->string('name');
            $table->string('name_key');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['utility', 'name_key']);
        });

        Schema::create('store_providers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('utility', 20);
            $table->foreignId('utility_provider_id')->constrained('utility_providers')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['store_id', 'utility']);
        });

        Schema::create('equipment_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_key')->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('equipment_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->nullable()->unique();
            $table->string('name');
            $table->string('name_key')->unique();
            $table->foreignId('equipment_group_id')->constrained('equipment_groups');
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('equipment_type_issue', function (Blueprint $table) {
            $table->foreignId('equipment_type_id')->constrained('equipment_types')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->primary(['equipment_type_id', 'issue_id']);
            $table->index('issue_id');
        });

        Schema::create('equipment_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('equipment_type_id')->constrained('equipment_types');
            $table->string('name');
            $table->string('manufacturer')->nullable();
            $table->string('model_number')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('location_in_store')->nullable();
            $table->date('installed_on')->nullable();
            $table->date('warranty_until')->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('equipment_stays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_unit_id')->constrained('equipment_units')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Set only on the photos of an equipment unit.
        Schema::table('attachments', function (Blueprint $table) {
            $table->string('photo_type', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropColumn('photo_type');
        });
        foreach (['equipment_stays', 'equipment_units', 'equipment_type_issue', 'equipment_types', 'equipment_groups', 'store_providers', 'utility_providers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
