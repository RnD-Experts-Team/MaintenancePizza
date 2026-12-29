<?php

use App\Support\NameKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The utilities a store is supplied with become a list the office edits
 * (docs/MAINTENANCE.md §8), starting with the five that were fixed in code.
 * Their codes are what utility_providers and store_providers already hold.
 * Equipment groups can be deleted, like the types in them.
 */
return new class extends Migration {
    private const START = [
        'internet' => 'Internet',
        'water' => 'Water',
        'gas' => 'Gas',
        'power' => 'Power / Electricity',
        'waste' => 'Waste Management',
    ];

    public function up(): void
    {
        Schema::create('utilities', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name');
            $table->string('name_key')->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $order = 0;
        foreach (self::START as $code => $name) {
            DB::table('utilities')->insert([
                'code' => $code,
                'name' => $name,
                'name_key' => NameKey::of($name),
                'sort_order' => ++$order,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('equipment_groups', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_groups', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
        Schema::dropIfExists('utilities');
    }
};
