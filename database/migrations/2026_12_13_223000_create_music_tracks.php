<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('music_tracks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('school_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('revision_id')->nullable()->constrained('scenario_revisions')->nullOnDelete();
            $t->string('stage_id')->nullable();
            $t->string('stage_title')->nullable();
            $t->string('title');
            $t->jsonb('settings');
            $t->jsonb('score')->nullable();
            $t->string('status')->default('queued');
            $t->string('source')->nullable();
            $t->boolean('favorite')->default(false);
            $t->timestampsTz();
            $t->index(['school_id', 'user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('music_tracks');
    }
};
