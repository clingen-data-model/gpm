<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('expert_panel_inactivation_requests', function (Blueprint $table) {
            $table->unsignedInteger('review_round')->default(1);
        });
        Schema::create('inactivation_judgements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('expert_panel_inactivation_requests')->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people');
            $table->unsignedInteger('review_round');
            $table->string('decision', 32);
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->unique(['request_id', 'review_round', 'person_id'], 'inactivation_judgement_reviewer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inactivation_judgements');
        Schema::table('expert_panel_inactivation_requests', fn (Blueprint $table) => $table->dropColumn('review_round'));
    }
};
