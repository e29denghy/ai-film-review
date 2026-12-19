<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null preserves the original boundary semantics of already sealed runs.
        Schema::table('review_runs', fn (Blueprint $table) => $table->unsignedInteger('answer_through')->nullable());
    }

    public function down(): void
    {
        Schema::table('review_runs', fn (Blueprint $table) => $table->dropColumn('answer_through'));
    }
};
