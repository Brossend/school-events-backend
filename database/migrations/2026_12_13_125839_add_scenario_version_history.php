<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('scenario_revisions', function (Blueprint $table) {
            $table->integer('display_number')->nullable();
            $table->integer('parent_number')->nullable();
            $table->uuid('source_revision_id')->nullable();
        });
        Schema::create('retired_scenario_revisions', function (Blueprint $table) {
            $table->foreignUuid('revision_id')->primary()->constrained('scenario_revisions')->cascadeOnDelete();
            $table->uuid('user_id');
            $table->string('reason');
            $table->timestampTz('retired_at');
        });
        Schema::table('export_jobs', function (Blueprint $table) {
            $table->boolean('historical')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('export_jobs', function (Blueprint $table) {
            $table->dropColumn('historical');
        });
        Schema::dropIfExists('retired_scenario_revisions');
        Schema::table('scenario_revisions', function (Blueprint $table) {
            $table->dropColumn(['display_number', 'parent_number', 'source_revision_id']);
        });
    }
};
