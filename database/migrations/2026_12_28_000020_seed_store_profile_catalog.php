<?php

use App\Support\StoreProfileSeed;
use Illuminate\Database\Migrations\Migration;

/**
 * The starting providers, equipment types and issue links of the store profile.
 * Adds only what is missing; no store gets a provider or a unit. Nothing is
 * taken back on rollback: the tables go with the migration before this one.
 */
return new class extends Migration {
    public function up(): void
    {
        (new StoreProfileSeed())->run();
    }

    public function down(): void {}
};
