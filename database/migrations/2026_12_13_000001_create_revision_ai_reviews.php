<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revision_ai_reviews', function (Blueprint $table) {
            $table->foreignUuid('revision_id')->primary()->constrained('scenario_revisions')->cascadeOnDelete();
            $table->jsonb('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revision_ai_reviews');
    }
};
