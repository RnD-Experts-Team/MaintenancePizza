<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One troubleshooting guide, several issues (owner, 2026-12-08).
 *
 * The same problem often belongs to more than one catalog issue ("A sink or
 * faucet has a major leak" is a Sink, a Sink faucet/tap and a Leakage
 * problem). The guide is now written once and linked to every issue it
 * applies to, so editing it edits it everywhere.
 *
 * The guide's `issue_id` becomes a link in `issue_troubleshooting_guide`.
 * Existing guides keep their one issue; nothing is merged here.
 *
 * Rolling back puts each guide back on ONE issue (its lowest linked id): links
 * to any other issue are lost.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('issue_troubleshooting_guide', function (Blueprint $table) {
            $table->foreignId('troubleshooting_guide_id')->constrained('troubleshooting_guides')->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('issues')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['troubleshooting_guide_id', 'issue_id']);
            $table->index('issue_id');
        });

        DB::table('issue_troubleshooting_guide')->insertUsing(
            ['troubleshooting_guide_id', 'issue_id', 'created_at', 'updated_at'],
            DB::table('troubleshooting_guides')->select(['id', 'issue_id', 'created_at', 'updated_at'])
        );

        Schema::table('troubleshooting_guides', function (Blueprint $table) {
            $table->dropForeign(['issue_id']);
        });
        Schema::table('troubleshooting_guides', function (Blueprint $table) {
            $table->dropIndex('troubleshooting_guides_issue_index');
        });
        Schema::table('troubleshooting_guides', function (Blueprint $table) {
            $table->dropColumn('issue_id');
        });
    }

    public function down(): void
    {
        Schema::table('troubleshooting_guides', function (Blueprint $table) {
            $table->unsignedBigInteger('issue_id')->nullable()->after('id');
        });

        $first = DB::table('issue_troubleshooting_guide')
            ->selectRaw('troubleshooting_guide_id, MIN(issue_id) AS issue_id')
            ->groupBy('troubleshooting_guide_id')
            ->pluck('issue_id', 'troubleshooting_guide_id');
        foreach ($first as $guideId => $issueId) {
            DB::table('troubleshooting_guides')->where('id', $guideId)->update(['issue_id' => $issueId]);
        }
        // A guide on no issue had nowhere to go before this migration either.
        DB::table('troubleshooting_guides')->whereNull('issue_id')->delete();

        Schema::table('troubleshooting_guides', function (Blueprint $table) {
            $table->unsignedBigInteger('issue_id')->nullable(false)->change();
            $table->foreign('issue_id')->references('id')->on('issues')->cascadeOnDelete();
            $table->index('issue_id', 'troubleshooting_guides_issue_index');
        });

        Schema::dropIfExists('issue_troubleshooting_guide');
    }
};
