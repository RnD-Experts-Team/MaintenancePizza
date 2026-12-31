<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the warehouse finds a part by (docs/MAINTENANCE.md §1 "Parts"): the
 * number written on it, its Arabic name, whether it is new or used, and what
 * it is used for -- a category from a list the office edits.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('part_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_key')->unique();
            $table->string('name_ar')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('parts', function (Blueprint $table) {
            $table->string('name_ar')->nullable()->after('name_key');
            $table->string('code', 32)->nullable()->unique()->after('name_ar');
            $table->foreignId('part_category_id')->nullable()->after('code')->constrained('part_categories')->restrictOnDelete();
            $table->string('condition', 8)->nullable()->after('part_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('parts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('part_category_id');
            $table->dropUnique(['code']);
            $table->dropColumn(['name_ar', 'code', 'condition']);
        });
        Schema::dropIfExists('part_categories');
    }
};
