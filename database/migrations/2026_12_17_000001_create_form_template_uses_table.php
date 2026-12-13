<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connected template library T5: which templates a person last started a form from, in which company, for the
 * "Recently used" row. One row per person, company and template, moved forward on each use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_template_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('ref', 120);
            $table->timestamp('used_at');
            $table->unique(['user_id', 'team_id', 'kind', 'ref']);
            $table->index(['user_id', 'team_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_template_uses');
    }
};
