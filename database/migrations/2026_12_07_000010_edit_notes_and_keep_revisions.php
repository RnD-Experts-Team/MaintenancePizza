<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editing an update (a note) on a ticket, and keeping what it replaced.
 *
 * `note_revisions` holds what a note looked like just BEFORE somebody edited
 * it -- body, privacy and the files it carried -- frozen as JSON. Append-only,
 * oldest first; the note itself always holds the current version, which is
 * never reconstructed from here. The same shape as `payment_revisions`. A
 * note's files are soft-deleted rather than destroyed, so a photo an edit
 * took off still reads back from the snapshot that names it.
 *
 * `notes.edited_at` says the note was edited at all. It is not `updated_at`:
 * locking a note, or touching its owner, moves that one too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('note_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('note_id')->constrained('notes')->cascadeOnDelete();
            $table->json('snapshot');
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('notes', function (Blueprint $table) {
            $table->timestamp('edited_at')->nullable()->after('locked_at');
        });
    }

    public function down(): void
    {
        Schema::table('notes', function (Blueprint $table) {
            $table->dropColumn('edited_at');
        });

        Schema::dropIfExists('note_revisions');
    }
};
